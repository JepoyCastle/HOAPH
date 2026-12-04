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
    navToken: 0,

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
        const text = await res.text();
        let parsed = null;
        if (text) {
            try {
                parsed = JSON.parse(text);
            } catch {
                throw new Error('Invalid API response');
            }
        } else if (res.status !== 204) {
            throw new Error('Empty API response');
        }

        // Failed login / wrong current password also use 401/403. Only a
        // mid-session 401 should dump the operator back to the login screen.
        const authActions = ['login', 'forgot_password', 'validate_reset_token', 'reset_password', 'change_password'];
        if (res.status === 401 && this.user && !authActions.includes(action)) {
            this.user = null;
            this.csrfToken = '';
            this.toast(parsed?.message || 'Session expired. Please sign in again.', 'warning');
            this.render();
        }
        return parsed;
    },

    // ── Router ───────────────────────────────────────────────────────────────
    navigate() {
        this.hideGuideTip?.();
        const token = ++this.navToken;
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

        const sidebarPage = page === 'tenant' ? 'tenants' : page;
        document.querySelectorAll('.sidebar .nav-link').forEach(el => {
            el.classList.toggle('active', /** @type {HTMLElement} */ (el).dataset.page === sidebarPage);
        });

        switch (page) {
            case 'dashboard':        this.renderDashboard(content, token); break;
            case 'tenants':          this.renderTenants(content, token); break;
            case 'tenant':           this.renderTenantDetail(content, rest[0], rest[1] || 'overview', token); break;
            case 'admins':           this.renderPlatformAdmins(content, token); break;
            case 'audit':            this.renderAuditLog(content, token); break;
            case 'files':            this.renderFileBrowser(content, token); break;
            case 'phpmyadmin':       this.renderPhpMyAdmin(content, token); break;
            case 'change-password':  this.renderChangePassword(content); break;
            default:                 this.renderDashboard(content, token); break;
        }
    },

    isNavCurrent(token) {
        return token === this.navToken;
    },

    // ── Shared: show/hide toggle for a password input ───────────────────────
    bindPasswordToggle(inputId, btnId) {
        const input = /** @type {HTMLInputElement} */ (document.getElementById(inputId));
        const btn = document.getElementById(btnId);
        btn?.addEventListener('click', () => {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.innerHTML = `<i class="bi bi-eye${show ? '-slash' : ''}"></i>`;
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    },

    // ── Layout ───────────────────────────────────────────────────────────────
    render() {
        const app = document.getElementById('app');
        if (!this.user) {
            this.renderLogin();
            return;
        }
        app.innerHTML = `
            <button id="sidebar-toggle" class="btn btn-dark d-md-none position-fixed" style="top:.5rem;left:.5rem;z-index:200;padding:.25rem .55rem;" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false">
                <i class="bi bi-list"></i>
            </button>
            <div id="sidebar-backdrop" class="sidebar-backdrop" hidden></div>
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
                    <a class="nav-link" href="#admins" data-page="admins">
                        <i class="bi bi-shield-lock"></i>Platform Admins
                    </a>
                    <a class="nav-link" href="#audit" data-page="audit">
                        <i class="bi bi-journal-text"></i>Audit Log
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

        // H17: mobile navigation — hamburger toggles the off-canvas sidebar,
        // and choosing a destination closes it again.
        const _sbToggle = document.getElementById('sidebar-toggle');
        const _sb = document.getElementById('sidebar');
        const _sbBackdrop = document.getElementById('sidebar-backdrop');
        const setSidebar = (open) => {
            _sb?.classList.toggle('show', open);
            _sbBackdrop?.classList.toggle('show', open);
            if (_sbBackdrop) _sbBackdrop.hidden = !open;
            _sbToggle?.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        _sbToggle?.addEventListener('click', () => setSidebar(!_sb?.classList.contains('show')));
        _sbBackdrop?.addEventListener('click', () => setSidebar(false));
        document.querySelectorAll('#sidebar .nav-link').forEach(link => {
            link.addEventListener('click', () => setSidebar(false));
        });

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
            <div class="login-wrap">
            <div id="login-page">
                <div class="card">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h1 class="h4 mt-2 mb-1">Platform Admin</h1>
                            <small class="text-secondary">HOA PH SaaS Management</small>
                        </div>
                        <form id="login-form">
                            <div class="mb-3">
                                <label class="form-label" for="login-username">Username
                                    <button type="button" class="guide-help-btn" data-guide-title="Username" data-guide="Use your platform admin username, not the tenant officer login." aria-label="Username help">?</button>
                                </label>
                                <input type="text" class="form-control" id="login-username" required autofocus autocomplete="username">
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="login-password">Password
                                    <button type="button" class="guide-help-btn" data-guide-title="Password" data-guide="Forgot it? Use the link under Sign In. The reset email only works for verified platform admin accounts." aria-label="Password help">?</button>
                                </label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="login-password" required autocomplete="current-password">
                                    <button class="btn btn-outline-secondary" type="button" id="login-toggle-pw" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                </div>
                            </div>
                            <div id="login-error" class="alert alert-danger small d-none" role="alert"></div>
                            <button type="submit" class="btn btn-primary w-100" id="login-btn">
                                <i class="bi bi-shield-lock me-1"></i>Sign In
                            </button>
                            <div class="text-center mt-3">
                                <a href="#forgot-password" class="text-secondary small">Forgot password?</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            </div>
        `;

        this.bindPasswordToggle('login-password', 'login-toggle-pw');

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
        this.bindGuideHelp();
        this.maybeStartAdminGuide('login');
    },

    // ── Forgot Password ──────────────────────────────────────────────────────
    renderForgotPassword() {
        document.getElementById('app').innerHTML = `
            <div class="login-wrap">
            <div id="login-page">
                <div class="card">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h1 class="h4 mt-2 mb-1">Reset Password</h1>
                            <small class="text-secondary">Platform Admin — HOA PH</small>
                        </div>
                        <form id="forgot-form">
                            <div class="mb-3">
                                <label class="form-label" for="forgot-email">Email address</label>
                                <input type="email" class="form-control" id="forgot-email" required autofocus autocomplete="email">
                            </div>
                            <div id="forgot-msg" class="alert small d-none"></div>
                            <button type="submit" class="btn btn-primary w-100" id="forgot-btn">
                                <i class="bi bi-envelope me-1"></i>Send Reset Link
                            </button>
                            <div class="text-center mt-3">
                                <a href="#dashboard" class="text-secondary small" id="back-to-login">Back to login</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            </div>
        `;

        document.getElementById('back-to-login').addEventListener('click', (e) => {
            e.preventDefault();
            location.hash = '';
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
            <div class="login-wrap">
            <div id="login-page">
                <div class="card">
                    <div class="card-body p-4">
                        <div class="text-center mb-4">
                            <i class="bi bi-buildings fs-1 text-primary"></i>
                            <h1 class="h4 mt-2 mb-1">Choose New Password</h1>
                            <small class="text-secondary">Platform Admin — HOA PH</small>
                        </div>
                        <div id="reset-checking" class="text-center py-3">
                            <div class="spinner-border spinner-border-sm me-2"></div>Validating link...
                        </div>
                        <form id="reset-form" class="d-none">
                            <div class="mb-3">
                                <label class="form-label">New Password</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="reset-pw" minlength="8" required autocomplete="new-password">
                                    <button class="btn btn-outline-secondary" type="button" id="reset-pw-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Confirm Password</label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="reset-pw2" minlength="8" required autocomplete="new-password">
                                    <button class="btn btn-outline-secondary" type="button" id="reset-pw2-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                </div>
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
            </div>
        `;

        this.bindPasswordToggle('reset-pw', 'reset-pw-toggle');
        this.bindPasswordToggle('reset-pw2', 'reset-pw2-toggle');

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
                                    <label class="form-label" for="cpw-current">Current Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" id="cpw-current" required autocomplete="current-password">
                                        <button class="btn btn-outline-secondary" type="button" id="cpw-current-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="cpw-new">New Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" id="cpw-new" minlength="8" required autocomplete="new-password">
                                        <button class="btn btn-outline-secondary" type="button" id="cpw-new-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                    </div>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label" for="cpw-confirm">Confirm New Password</label>
                                    <div class="input-group">
                                        <input type="password" class="form-control" id="cpw-confirm" minlength="8" required autocomplete="new-password">
                                        <button class="btn btn-outline-secondary" type="button" id="cpw-confirm-toggle" aria-label="Show password"><i class="bi bi-eye"></i></button>
                                    </div>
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

        this.bindPasswordToggle('cpw-current', 'cpw-current-toggle');
        this.bindPasswordToggle('cpw-new', 'cpw-new-toggle');
        this.bindPasswordToggle('cpw-confirm', 'cpw-confirm-toggle');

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
                    setTimeout(() => {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-lock me-1"></i>Update Password';
                    }, 1500);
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
    async renderDashboard(container, token = this.navToken) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-speedometer2 me-2"></i>Dashboard</h4>
                <span class="text-muted small">Welcome, ${this.esc(this.user.full_name)}</span>
            </div>
            <div class="text-center p-5"><div class="spinner-border"></div></div>
        `;

        const res = await this.api('get_platform_stats');
        if (!this.isNavCurrent(token)) return;
        if (res?.status !== 'success') {
            container.innerHTML = `
                <div class="topbar"><h4 class="mb-0"><i class="bi bi-speedometer2 me-2"></i>Dashboard</h4></div>
                <div class="alert alert-danger">Failed to load stats.</div>
            `;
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
                    <a href="#tenants" class="stat-card clickable d-block">
                        <div class="stat-value text-primary">${s.total_tenants || 0}</div>
                        <div class="stat-label">Total Tenants</div>
                    </a>
                </div>
                <div class="col-6 col-lg-3">
                    <a href="#tenants" class="stat-card clickable d-block" id="dash-filter-active">
                        <div class="stat-value text-success">${byStatus['active'] || 0}</div>
                        <div class="stat-label">Active</div>
                    </a>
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

            <!-- Recurring Revenue + 7d -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-success">₱${this.formatMoney(s.mrr || 0)}</div>
                        <div class="stat-label">MRR</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-success">₱${this.formatMoney(s.arr || 0)}</div>
                        <div class="stat-label">ARR</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-warning">${s.new_tenants_7d || 0}</div>
                        <div class="stat-label">New (7 days)</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="stat-card">
                        <div class="stat-value text-secondary">₱${this.formatMoney(s.revenue_total || 0)}</div>
                        <div class="stat-label">Lifetime Revenue</div>
                    </div>
                </div>
            </div>

            <!-- By Plan -->
            <div class="row g-3 mb-4">
                <div class="col-lg-6">
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Tenants by Plan</strong></div>
                        <div class="card-body">
                            ${['trial', 'community'].map(p => `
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
            <div class="card bg-dark border-secondary mb-4">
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

            ${(s.recent_tenants || []).length ? `
            <div class="card bg-dark border-secondary mb-4">
                <div class="card-header d-flex justify-content-between"><strong>Recent Tenants</strong><a href="#tenants" class="small text-info">View all →</a></div>
                <div class="card-body p-0">
                    <table class="table table-dark-custom table-sm mb-0">
                        <thead><tr><th scope="col">HOA Name</th><th scope="col">Slug</th><th scope="col">Plan</th><th scope="col">Status</th><th scope="col">Created</th></tr></thead>
                        <tbody>
                            ${s.recent_tenants.map(t => `
                                <tr>
                                    <td><a href="#tenant/${t.id}" class="text-info">${this.esc(t.hoa_name)}</a></td>
                                    <td class="text-muted small">${this.esc(t.slug)}</td>
                                    <td><span class="badge badge-plan-${t.plan}">${t.plan}</span></td>
                                    <td><span class="badge badge-status-${t.status}">${t.status}</span></td>
                                    <td class="small text-muted">${new Date(t.created_at).toLocaleDateString()}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
            ` : '<div class="alert alert-secondary">No tenants yet. New HOA signups will appear here.</div>'}

            <!-- Recent Admin Actions -->
            ${(s.recent_actions || []).length ? `
            <div class="card bg-dark border-secondary">
                <div class="card-header d-flex justify-content-between"><strong>Recent Admin Actions</strong><a href="#audit" class="small text-info">View all →</a></div>
                <div class="card-body p-0">
                    <table class="table table-dark-custom table-sm mb-0">
                        <thead><tr><th scope="col">When</th><th scope="col">Admin</th><th scope="col">Action</th><th scope="col">Summary</th></tr></thead>
                        <tbody>
                            ${s.recent_actions.map(a => `
                                <tr>
                                    <td class="small">${new Date(a.created_at).toLocaleString()}</td>
                                    <td class="small">${this.esc(a.admin_name)}</td>
                                    <td><span class="badge bg-secondary">${this.esc(a.action)}</span></td>
                                    <td class="small">${a.tenant_id ? `<a href="#tenant/${a.tenant_id}" class="text-info">${this.esc(a.tenant_name || '#' + a.tenant_id)}</a> · ` : ''}${this.esc(a.summary)}</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
            ` : ''}
        `;
    },

    // ── Tenants List ─────────────────────────────────────────────────────────
    async renderTenants(container, token = this.navToken) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-building me-2"></i>Tenants</h4>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-4">
                    <input type="text" class="form-control form-control-sm" id="tenant-search" placeholder="Search name, slug, owner, or email...">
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
                        <option value="community">Community</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-sm btn-outline-primary w-100" id="tenant-refresh-btn">
                        <i class="bi bi-arrow-clockwise me-1"></i>Refresh
                    </button>
                </div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-3">
                    <input type="text" class="form-control form-control-sm" id="tenant-tag-filter" placeholder="Tag (e.g. priority)">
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
            const tag    = /** @type {HTMLInputElement} */ (document.getElementById('tenant-tag-filter'))?.value || '';

            const tbl = document.getElementById('tenants-table-container');
            tbl.innerHTML = '<div class="text-center p-4"><div class="spinner-border"></div></div>';

            const res = await this.api('get_tenants', { search, status, plan, tag });
            if (!this.isNavCurrent(token)) return;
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
                                <th scope="col">Setup &amp; Activity</th>
                                <th scope="col">Subscription</th>
                                <th scope="col">Owner</th>
                                <th scope="col">Created</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${tenants.map(t => {
                                const trialBadge = this.trialBadge(t);
                                const verifiedIcon = t.owner_email_verified
                                    ? '<i class="bi bi-patch-check-fill text-success" title="Email verified"></i>'
                                    : '<i class="bi bi-exclamation-circle text-warning" title="Email not verified"></i>';
                                const paid30 = Number(t.paid_30d || 0) > 0
                                    ? `<br><small class="text-success">₱${this.formatMoney(t.paid_30d)} paid 30d</small>` : '';
                                const wizardBadge = Number(t.wizard_completed) === 1
                                    ? '<span class="badge bg-success" title="Setup wizard completed"><i class="bi bi-check-circle me-1"></i>Setup done</span>'
                                    : '<span class="badge bg-warning text-dark" title="Setup wizard not yet completed"><i class="bi bi-hourglass-split me-1"></i>Setup pending</span>';
                                const lastLogin = this.formatRelativeTime(t.owner_last_login);
                                const loginLine = t.owner_last_login
                                    ? `<br><small class="text-muted" title="${new Date(t.owner_last_login).toLocaleString()}"><i class="bi bi-box-arrow-in-right me-1"></i>${lastLogin}</small>`
                                    : '<br><small class="text-danger"><i class="bi bi-slash-circle me-1"></i>Never logged in</small>';
                                return `
                                <tr>
                                    <td><a href="#tenant/${t.id}" class="text-info fw-semibold">${this.esc(t.hoa_name)}</a></td>
                                    <td class="text-muted small">${this.esc(t.slug)}</td>
                                    <td><span class="badge badge-plan-${t.plan}">${t.plan}</span>${trialBadge}</td>
                                    <td><span class="badge badge-status-${t.status}">${t.status}</span></td>
                                    <td class="small">${wizardBadge}${loginLine}</td>
                                    <td>
                                        ${t.sub_status ? `<span class="badge badge-status-${t.sub_status}">${t.sub_status}</span>` : '<span class="text-muted">—</span>'}
                                        ${t.sub_amount ? `<br><small class="text-muted">₱${this.formatMoney(t.sub_amount)}/${t.billing_cycle || 'mo'}</small>` : ''}
                                        ${paid30}
                                    </td>
                                    <td class="small">${verifiedIcon} ${this.esc(t.owner_name || '—')}<br><span class="text-muted">${this.esc(t.owner_email || '')}</span></td>
                                    <td class="small text-muted">${new Date(t.created_at).toLocaleDateString()}</td>
                                    <td>
                                        <a href="#tenant/${t.id}" class="btn btn-sm btn-outline-info" title="View Details"><i class="bi bi-eye"></i></a>
                                        ${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="Open Instance"><i class="bi bi-box-arrow-up-right"></i></a>` : ''}
                                    </td>
                                </tr>`;
                            }).join('')}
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
        document.getElementById('tenant-tag-filter')?.addEventListener('input', () => {
            clearTimeout(debounce);
            debounce = setTimeout(loadTenants, 400);
        });
        document.getElementById('tenant-refresh-btn')?.addEventListener('click', loadTenants);
    },

    // ── Tenant Detail ────────────────────────────────────────────────────────
    async renderTenantDetail(container, tenantId, activeTab = 'overview', token = this.navToken) {
        if (!tenantId) { location.hash = '#tenants'; return; }

        container.innerHTML = '<div class="text-center p-5"><div class="spinner-border"></div></div>';

        const res = await this.api('get_tenant_detail', { tenant_id: tenantId });
        if (!this.isNavCurrent(token)) return;
        if (res?.status !== 'success') {
            container.innerHTML = `<div class="alert alert-danger">${this.esc(res?.message || 'Failed to load tenant.')}</div>`;
            return;
        }

        const t = res.data;
        const creds = t.db_credentials;
        const dbHealth = t.db_health || { status: 'unknown', message: '' };
        const dbBadge = ({ ok: 'success', degraded: 'warning text-dark', error: 'danger', unknown: 'secondary' })[dbHealth.status] || 'secondary';
        const trialPill = this.trialBadge(t, true);

        container.innerHTML = `
            <div class="topbar">
                <div>
                    <a href="#tenants" class="text-muted small"><i class="bi bi-arrow-left me-1"></i>Back to Tenants</a>
                    <h4 class="mb-0 mt-1">${this.esc(t.hoa_name)} ${trialPill}
                        <span class="badge bg-${dbBadge} ms-1" id="db-health-badge"><i class="bi bi-database me-1"></i>${this.esc(dbHealth.status)}</span>
                    </h4>
                </div>
                <div class="d-flex gap-2">
                    ${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info"><i class="bi bi-box-arrow-up-right me-1"></i>Open Instance</a>` : ''}
                    <button class="btn btn-sm btn-outline-secondary" id="ta-refresh"><i class="bi bi-arrow-clockwise"></i></button>
                </div>
            </div>

            <!-- Header strip -->
            <div class="row g-3 mb-3">
                <div class="col-md-3"><div class="stat-card"><div class="stat-value text-primary">${t.property_count ?? '—'}</div><div class="stat-label">Properties</div></div></div>
                <div class="col-md-3"><div class="stat-card"><div class="stat-value text-info">${t.homeowner_count ?? '—'}</div><div class="stat-label">Homeowners</div></div></div>
                <div class="col-md-3"><div class="stat-card"><div class="stat-value text-success">₱${this.formatMoney(t.paid_total || 0)}</div><div class="stat-label">Paid Lifetime</div></div></div>
                <div class="col-md-3"><div class="stat-card"><div class="stat-value text-warning">${t.db_size_mb != null ? t.db_size_mb + ' MB' : '—'}</div><div class="stat-label">DB Size</div></div></div>
            </div>

            <!-- Onboarding completeness (read-only — officer roster + COA have no in-app management screen yet, so this is visibility for support, not an action to take) -->
            <div class="card bg-dark border-secondary mb-3">
                <div class="card-body py-2 d-flex align-items-center flex-wrap gap-3 small">
                    <strong class="text-muted"><i class="bi bi-clipboard-check me-1"></i>Onboarding:</strong>
                    ${Number(t.wizard_completed) === 1
                        ? '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Setup wizard done</span>'
                        : '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Setup wizard pending</span>'}
                    <span>${t.officer_count ?? 0} officer(s) on roster</span>
                    ${t.coa_seeded
                        ? '<span class="badge bg-success bg-opacity-25 text-success"><i class="bi bi-check-lg me-1"></i>Chart of Accounts seeded</span>'
                        : '<span class="badge bg-warning bg-opacity-25 text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Chart of Accounts empty</span>'}
                </div>
            </div>

            <!-- Tabs -->
            <ul class="nav nav-tabs mb-3" id="tenant-tabs">
                ${[
                    ['overview',  'bi-info-circle',  'Overview'],
                    ['payments',  'bi-receipt',      `Payments (${(t.payments || []).length})`],
                    ['users',     'bi-people',       `Users (${(t.users || []).length})`],
                    ['logins',    'bi-shield-lock',  `Login Attempts (${(t.login_attempts || []).length})`],
                    ['audit',     'bi-journal-text', `Audit (${(t.audit || []).length})`],
                    ['db',        'bi-database',     'Database'],
                ].map(([k, ic, lbl]) => `
                    <li class="nav-item"><a class="nav-link ${k === activeTab ? 'active' : ''}" href="#tenant/${tenantId}/${k}"><i class="bi ${ic} me-1"></i>${lbl}</a></li>
                `).join('')}
            </ul>

            <div class="row g-3">
                <div class="col-lg-8">
                    <div id="tab-content"></div>
                </div>
                <div class="col-lg-4">
                    <!-- Quick Actions -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong><i class="bi bi-lightning-charge me-1"></i>Quick Actions</strong></div>
                        <div class="card-body">
                            <div class="d-grid gap-2">
                                ${t.status !== 'active'      ? `<button class="btn btn-sm btn-outline-success" data-op="activate"><i class="bi bi-play-circle me-1"></i>Activate</button>` : ''}
                                ${t.status !== 'suspended'   ? `<button class="btn btn-sm btn-outline-warning" data-op="suspend"><i class="bi bi-pause-circle me-1"></i>Suspend</button>` : ''}
                                ${t.status === 'cancelled'   ? `<button class="btn btn-sm btn-outline-info"    data-op="reactivate"><i class="bi bi-arrow-counterclockwise me-1"></i>Reactivate</button>` : ''}
                                ${t.status !== 'cancelled'   ? `<button class="btn btn-sm btn-outline-danger"  data-op="cancel"><i class="bi bi-x-circle me-1"></i>Cancel Tenant</button>` : ''}
                                <button class="btn btn-sm btn-outline-primary" data-op="extend_trial"><i class="bi bi-calendar-plus me-1"></i>Extend Trial</button>
                                <hr class="my-2">
                                ${!t.owner_email_verified ? `<button class="btn btn-sm btn-outline-success" data-op="mark_email_verified"><i class="bi bi-patch-check me-1"></i>Mark Email Verified</button>` : ''}
                                <button class="btn btn-sm btn-outline-info" data-op="resend_verification"><i class="bi bi-envelope-arrow-up me-1"></i>Resend Verification</button>
                                <button class="btn btn-sm btn-outline-info" data-op="send_password_reset"><i class="bi bi-envelope-paper me-1"></i>Send Password Reset</button>
                                <button class="btn btn-sm btn-outline-warning" data-op="set_temp_password"><i class="bi bi-key me-1"></i>Set Temp Password</button>
                                <hr class="my-2">
                                <button class="btn btn-sm btn-outline-secondary" data-op="refresh_db_health"><i class="bi bi-activity me-1"></i>Refresh DB Health</button>
                            </div>
                        </div>
                    </div>

                    <!-- Plan / Status / Notes / Tags -->
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong><i class="bi bi-pencil-square me-1"></i>Edit Tenant</strong></div>
                        <div class="card-body">
                            <label class="form-label small">Plan</label>
                            <select class="form-select form-select-sm mb-2" id="edit-plan">
                                ${['trial', 'community'].map(p =>
                                    `<option value="${p}" ${p === t.plan ? 'selected' : ''}>${p}</option>`
                                ).join('')}
                            </select>
                            <label class="form-label small">Status</label>
                            <select class="form-select form-select-sm mb-2" id="edit-status">
                                ${['active', 'pending_verification', 'pending_provisioning', 'suspended', 'cancelled'].map(s =>
                                    `<option value="${s}" ${s === t.status ? 'selected' : ''}>${s}</option>`
                                ).join('')}
                            </select>
                            <label class="form-label small">Tags <small class="text-muted">(comma-separated)</small></label>
                            <input type="text" class="form-control form-control-sm mb-2" id="edit-tags" value="${this.esc(t.admin_tags || '')}" placeholder="priority, vip">
                            <label class="form-label small">Internal Notes</label>
                            <textarea class="form-control form-control-sm" id="edit-notes" rows="4" placeholder="Notes visible only to platform admins...">${this.esc(t.admin_notes || '')}</textarea>
                            <button class="btn btn-sm btn-warning w-100 mt-2" id="save-tenant-btn"><i class="bi bi-check-lg me-1"></i>Save Changes</button>
                            <div id="tenant-save-status" class="small mt-2"></div>
                        </div>
                    </div>

                    <!-- DB Credentials -->
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong><i class="bi bi-database me-1"></i>Database Credentials</strong></div>
                        <div class="card-body">
                            ${creds ? `
                                <div class="mb-2"><small class="text-muted">Host</small><div class="cred-cell">${this.esc(creds.db_host)}</div></div>
                                <div class="mb-2"><small class="text-muted">Database</small><div class="cred-cell d-flex justify-content-between">${this.esc(creds.db_name)} <i class="bi bi-clipboard copy-btn" data-copy="${this.esc(creds.db_name)}" title="Copy"></i></div></div>
                                <div class="mb-2"><small class="text-muted">User</small><div class="cred-cell d-flex justify-content-between">${this.esc(creds.db_user)} <i class="bi bi-clipboard copy-btn" data-copy="${this.esc(creds.db_user)}" title="Copy"></i></div></div>
                                <div class="mb-2"><small class="text-muted">Password</small><div class="cred-cell">${this.esc(creds.db_pass_masked || '••••••••')}</div></div>
                                <div class="alert alert-${dbBadge} small p-2 mb-0" id="db-health-alert">${this.esc(dbHealth.message || '')}</div>
                            ` : `<span class="text-muted">No credentials available.</span><div class="alert alert-${dbBadge} small p-2 mt-2 mb-0" id="db-health-alert">${this.esc(dbHealth.message || '')}</div>`}
                        </div>
                    </div>
                </div>
            </div>
        `;

        // Render the active tab
        this._renderTenantTab(t, activeTab);

        // Wire refresh
        document.getElementById('ta-refresh')?.addEventListener('click', () => this.renderTenantDetail(container, tenantId, activeTab));

        // Wire save
        document.getElementById('save-tenant-btn')?.addEventListener('click', async () => {
            const btn = /** @type {HTMLButtonElement} */ (document.getElementById('save-tenant-btn'));
            const statusEl = document.getElementById('tenant-save-status');
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

            const r2 = await this.api('update_tenant', {
                tenant_id:   Number.parseInt(tenantId),
                plan:        /** @type {HTMLInputElement} */ (document.getElementById('edit-plan')).value,
                status:      /** @type {HTMLInputElement} */ (document.getElementById('edit-status')).value,
                admin_tags:  /** @type {HTMLInputElement} */ (document.getElementById('edit-tags')).value,
                admin_notes: /** @type {HTMLTextAreaElement} */ (document.getElementById('edit-notes')).value,
            }, 'POST');

            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Changes';

            if (r2?.status === 'success') {
                statusEl.innerHTML = '<span class="text-success">✔ Saved</span>';
                this.toast('Tenant updated', 'success');
                setTimeout(() => { statusEl.textContent = ''; }, 3000);
            } else {
                statusEl.innerHTML = `<span class="text-danger">✖ ${this.esc(r2?.message || 'Failed')}</span>`;
                this.toast(r2?.message || 'Save failed', 'danger');
            }
        });

        // Wire quick action buttons
        container.querySelectorAll('button[data-op]').forEach(btn => {
            btn.addEventListener('click', () => this.runTenantAction(t, /** @type {HTMLElement} */ (btn).dataset.op, container, tenantId, activeTab));
        });

        // Wire copy buttons
        container.querySelectorAll('.copy-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const value = /** @type {HTMLElement} */ (btn).dataset.copy || '';
                const done = () => {
                    btn.className = 'bi bi-clipboard-check copy-btn text-success';
                    setTimeout(() => { btn.className = 'bi bi-clipboard copy-btn'; }, 2000);
                };
                if (navigator.clipboard?.writeText) {
                    navigator.clipboard.writeText(value).then(done).catch(() => this.toast('Copy failed', 'danger'));
                } else {
                    this.toast('Copy is not available in this browser', 'warning');
                }
            });
        });
    },

    // ── Tenant tab content ───────────────────────────────────────────────────
    _renderTenantTab(t, tab) {
        const el = document.getElementById('tab-content');
        if (!el) return;

        switch (tab) {
            case 'payments':
                el.innerHTML = `
                    <div class="card bg-dark border-secondary">
                        <div class="card-header d-flex justify-content-between"><strong>Payments</strong><span class="text-success">₱${this.formatMoney(t.paid_total || 0)} total</span></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Date</th><th scope="col">Amount</th><th scope="col">Method</th><th scope="col">Status</th><th scope="col">Reference</th></tr></thead>
                                <tbody>
                                    ${(t.payments || []).map(p => `
                                        <tr>
                                            <td class="small">${p.paid_at ? new Date(p.paid_at).toLocaleString() : new Date(p.created_at).toLocaleString()}</td>
                                            <td>₱${this.formatMoney(p.amount)}</td>
                                            <td class="small">${this.esc(p.payment_method || '—')}</td>
                                            <td><span class="badge bg-${{paid: 'success', failed: 'danger', refunded: 'secondary'}[p.status] || 'warning'}">${p.status}</span></td>
                                            <td class="small text-muted">${this.esc(p.gateway_payment_id || '—')}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="5" class="text-center text-muted p-3">No payments.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                break;

            case 'users':
                el.innerHTML = `
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Users in this tenant</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Verified</th><th scope="col">Last Login</th></tr></thead>
                                <tbody>
                                    ${(t.users || []).map(u => `
                                        <tr>
                                            <td>${this.esc(u.full_name)}</td>
                                            <td class="small">${this.esc(u.email)}</td>
                                            <td><span class="badge bg-secondary">${u.role}</span></td>
                                            <td>${u.is_email_verified ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-warning"></i>'}</td>
                                            <td class="small text-muted">${u.last_login_at ? new Date(u.last_login_at).toLocaleString() : 'Never'}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="5" class="text-center text-muted p-3">No users.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                break;

            case 'logins':
                el.innerHTML = `
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Owner login attempts (last 30 days)</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">When</th><th scope="col">Email</th><th scope="col">IP</th></tr></thead>
                                <tbody>
                                    ${(t.login_attempts || []).map(a => `
                                        <tr>
                                            <td class="small">${new Date(a.attempted_at).toLocaleString()}</td>
                                            <td class="small">${this.esc(a.email)}</td>
                                            <td class="small text-muted">${this.esc(a.ip_address)}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="3" class="text-center text-muted p-3">No attempts logged.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                break;

            case 'audit':
                el.innerHTML = `
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Platform admin actions on this tenant</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">When</th><th scope="col">Admin</th><th scope="col">Action</th><th scope="col">Summary</th></tr></thead>
                                <tbody>
                                    ${(t.audit || []).map(a => `
                                        <tr>
                                            <td class="small">${new Date(a.created_at).toLocaleString()}</td>
                                            <td class="small">${this.esc(a.admin_name)}</td>
                                            <td><span class="badge bg-secondary">${this.esc(a.action)}</span></td>
                                            <td class="small">${this.esc(a.summary)}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="4" class="text-center text-muted p-3">No actions yet.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                break;

            case 'db':
                el.innerHTML = `
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong>Database Health</strong></div>
                        <div class="card-body">
                            <div class="row g-2">
                                <div class="col-md-6"><small class="text-muted">DB Name</small><div>${this.esc(t.db_name || '—')}</div></div>
                                <div class="col-md-6"><small class="text-muted">DB Size</small><div>${t.db_size_mb != null ? t.db_size_mb + ' MB' : '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Properties</small><div>${t.property_count ?? '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Homeowners</small><div>${t.homeowner_count ?? '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Users</small><div>${t.tenant_user_count ?? '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Wizard Completed</small><div>${t.wizard_completed ? 'Yes' : 'No'}</div></div>
                            </div>
                        </div>
                    </div>
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Subscription History</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Plan</th><th scope="col">Cycle</th><th scope="col">Status</th><th scope="col">Amount</th><th scope="col">Period</th></tr></thead>
                                <tbody>
                                    ${(t.subscriptions || []).map(s => `
                                        <tr>
                                            <td><span class="badge badge-plan-${s.plan}">${s.plan}</span></td>
                                            <td>${s.billing_cycle || '—'}</td>
                                            <td><span class="badge badge-status-${s.status}">${s.status}</span></td>
                                            <td>₱${this.formatMoney(s.amount || 0)}</td>
                                            <td class="small">${s.current_period_start ? new Date(s.current_period_start).toLocaleDateString() : '—'} → ${s.current_period_end ? new Date(s.current_period_end).toLocaleDateString() : '—'}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="5" class="text-center text-muted">No subscriptions.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
                break;

            default: // overview
                el.innerHTML = `
                    <div class="card bg-dark border-secondary mb-3">
                        <div class="card-header"><strong>Tenant Info</strong></div>
                        <div class="card-body">
                            <div class="row g-2">
                                <div class="col-md-6"><small class="text-muted">Slug</small><div>${this.esc(t.slug)}</div></div>
                                <div class="col-md-6"><small class="text-muted">Instance URL</small><div>${t.instance_url ? `<a href="${this.esc(t.instance_url)}" target="_blank" rel="noopener">${this.esc(t.instance_url)}</a>` : '—'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Owner</small><div>${this.esc(t.owner_name || '—')}<br><span class="text-muted small">${this.esc(t.owner_email || '')}</span></div></div>
                                <div class="col-md-6"><small class="text-muted">Owner Last Login</small><div>${t.owner_last_login ? new Date(t.owner_last_login).toLocaleString() : 'Never'}</div></div>
                                <div class="col-md-6"><small class="text-muted">Created</small><div>${new Date(t.created_at).toLocaleString()}</div></div>
                                <div class="col-md-6"><small class="text-muted">Trial Ends</small><div>${t.trial_ends_at ? new Date(t.trial_ends_at).toLocaleString() : '—'}</div></div>
                            </div>
                        </div>
                    </div>
                    ${t.admin_notes ? `<div class="card bg-dark border-secondary mb-3"><div class="card-header"><strong><i class="bi bi-sticky me-1"></i>Internal Notes</strong></div><div class="card-body"><pre class="mb-0" style="white-space:pre-wrap;font-size:.875rem">${this.esc(t.admin_notes)}</pre></div></div>` : ''}
                    <div class="card bg-dark border-secondary">
                        <div class="card-header"><strong>Recent Invoices</strong></div>
                        <div class="card-body p-0">
                            <table class="table table-dark-custom table-sm mb-0">
                                <thead><tr><th scope="col">Invoice</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col">Due</th></tr></thead>
                                <tbody>
                                    ${(t.invoices || []).map(inv => `
                                        <tr>
                                            <td class="small">${this.esc(inv.invoice_number)}</td>
                                            <td>₱${this.formatMoney(inv.amount)}</td>
                                            <td><span class="badge bg-${{paid: 'success', overdue: 'danger'}[inv.status] || 'warning'}">${inv.status}</span></td>
                                            <td class="small text-muted">${inv.due_date || '—'}</td>
                                        </tr>
                                    `).join('') || '<tr><td colspan="4" class="text-center text-muted p-3">No invoices.</td></tr>'}
                                </tbody>
                            </table>
                        </div>
                    </div>`;
        }
    },

    // ── Run a tenant action ──────────────────────────────────────────────────
    async runTenantAction(t, op, container, tenantId, activeTab) {
        const labels = {
            suspend: 'Suspend tenant',
            activate: 'Activate tenant',
            cancel: 'Cancel tenant',
            reactivate: 'Reactivate tenant',
            extend_trial: 'Extend trial',
            mark_email_verified: 'Mark owner email verified',
            send_password_reset: 'Send password reset email',
            set_temp_password: 'Generate temporary password',
            resend_verification: 'Resend verification email',
            refresh_db_health: 'Refresh DB health',
        };

        const payload = { tenant_id: Number.parseInt(tenantId), op };

        if (op === 'extend_trial') {
            const raw = globalThis.prompt('Extend trial by how many days?', '14');
            if (raw === null) return;
            const days = Number.parseInt(String(raw).trim(), 10);
            if (!Number.isFinite(days) || days < 1 || days > 365) {
                this.toast('Enter a whole number of days between 1 and 365.', 'warning');
                return;
            }
            payload.days = days;
        }
        if (op === 'cancel' || op === 'suspend') {
            const reason = globalThis.prompt(`${labels[op]} — reason (optional):`, '');
            if (reason === null) return;
            payload.reason = reason;
        }
        if (['mark_email_verified', 'set_temp_password', 'send_password_reset', 'resend_verification'].includes(op)) {
            if (!globalThis.confirm(`${labels[op]} for ${t.owner_email}?`)) return;
        } else if (['cancel', 'suspend', 'activate', 'reactivate'].includes(op)) {
            if (!globalThis.confirm(`${labels[op]}: ${t.hoa_name}?`)) return;
        }

        const res = await this.api('tenant_action', payload, 'POST');
        if (res?.status !== 'success') {
            this.toast(res?.message || 'Action failed', 'danger');
            return;
        }

        // Special-case responses
        if (op === 'set_temp_password' && res.temp_password) {
            globalThis.prompt('Temporary password (copy now — will not be shown again):', res.temp_password);
            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(res.temp_password).catch(() => {});
            }
        } else if (op === 'send_password_reset' && res.reset_url) {
            globalThis.prompt('Password reset link:', res.reset_url);
        } else if (op === 'refresh_db_health' && res.data) {
            // Patch the badge/alert in place — a full renderTenantDetail() reload would
            // re-fetch from the backend, which doesn't persist this probe result, and the
            // freshly-probed status would immediately be overwritten by "unknown" again.
            const dbBadgeClass = ({ ok: 'success', degraded: 'warning text-dark', error: 'danger', unknown: 'secondary' })[res.data.status] || 'secondary';
            const badge = document.getElementById('db-health-badge');
            if (badge) {
                badge.className = `badge bg-${dbBadgeClass} ms-1`;
                badge.innerHTML = `<i class="bi bi-database me-1"></i>${this.esc(res.data.status)}`;
            }
            const alertBox = document.getElementById('db-health-alert');
            if (alertBox) {
                alertBox.className = `alert alert-${dbBadgeClass} small p-2 mb-0`;
                alertBox.textContent = res.data.message || '';
            }
            this.toast(`DB: ${res.data.message}`, res.data.status === 'ok' ? 'success' : 'warning');
        }

        if (op !== 'refresh_db_health') {
            this.toast(res.message || 'Done', 'success');
        }

        // Reload detail
        if (!['set_temp_password', 'send_password_reset', 'refresh_db_health'].includes(op)) {
            this.renderTenantDetail(container, tenantId, activeTab);
        }
    },

    // ── File Browser ─────────────────────────────────────────────────────────
    fileBrowserPath: '',

    async renderFileBrowser(container, token = this.navToken) {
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
            if (!this.isNavCurrent(token)) return;
            this.fileBrowserPath = path;
            const tree = document.getElementById('fb-tree');
            tree.innerHTML = '<div class="text-center p-3"><div class="spinner-border spinner-border-sm"></div></div>';

            const res = await this.api('browse_files', { path });
            if (!this.isNavCurrent(token)) return;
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

        if (!this.isNavCurrent(token)) return;
        await loadDir('');
    },

    // ── phpMyAdmin ───────────────────────────────────────────────────────────
    async renderPhpMyAdmin(container, token = this.navToken) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-database me-2"></i>phpMyAdmin Access</h4>
            </div>
            <div class="card bg-dark border-secondary mb-3">
                <div class="card-body">
                    <p class="mb-2">phpMyAdmin is not exposed on the public admin host. Open a tenant's database from its detail page credentials over an SSH tunnel, or from the VPS itself.</p>
                    <p class="text-muted small mb-0">Database names and row counts for live tenants are listed below. Passwords stay on the tenant detail page.</p>
                </div>
            </div>
            <div class="card bg-dark border-secondary">
                <div class="card-header"><strong>Active Tenant Databases</strong></div>
                <div class="card-body p-0">
                    <div id="pma-tenants-loading" class="text-center p-4"><div class="spinner-border"></div></div>
                    <div id="pma-tenants-table"></div>
                </div>
            </div>
        `;

        const res = await this.api('get_tenant_stats');
        if (!this.isNavCurrent(token)) return;
        const loading = document.getElementById('pma-tenants-loading');
        if (loading) loading.style.display = 'none';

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

    // ── Platform Admins ──────────────────────────────────────────────────────
    async renderPlatformAdmins(container, token = this.navToken) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-shield-lock me-2"></i>Platform Admins</h4>
                <button class="btn btn-sm btn-primary" id="add-admin-btn"><i class="bi bi-plus-lg me-1"></i>Add Admin</button>
            </div>
            <div id="admins-table" class="card bg-dark border-secondary"><div class="card-body text-center"><div class="spinner-border"></div></div></div>

            <!-- Add Admin form (hidden by default) -->
            <div class="card bg-dark border-secondary mt-3 d-none" id="add-admin-form">
                <div class="card-header"><strong>Add Platform Admin</strong></div>
                <div class="card-body">
                    <div class="row g-2">
                        <div class="col-md-6"><label class="form-label small">Full name</label><input type="text" class="form-control form-control-sm" id="newadm-name"></div>
                        <div class="col-md-6"><label class="form-label small">Email</label><input type="email" class="form-control form-control-sm" id="newadm-email"></div>
                        <div class="col-md-6"><label class="form-label small">Username</label><input type="text" class="form-control form-control-sm" id="newadm-username"></div>
                        <div class="col-md-6"><label class="form-label small" for="newadm-password">Password (≥ 8 chars)</label><input type="password" class="form-control form-control-sm" id="newadm-password" autocomplete="new-password"></div>
                    </div>
                    <button class="btn btn-sm btn-success mt-3" id="newadm-submit"><i class="bi bi-check-lg me-1"></i>Create</button>
                    <button class="btn btn-sm btn-outline-secondary mt-3" id="newadm-cancel">Cancel</button>
                </div>
            </div>
        `;

        const load = async () => {
            const res = await this.api('list_platform_admins');
            if (!this.isNavCurrent(token)) return;
            const wrap = document.getElementById('admins-table');
            if (res?.status !== 'success') {
                wrap.innerHTML = '<div class="card-body text-danger">Failed to load admins.</div>';
                return;
            }
            const admins = res.data || [];
            wrap.innerHTML = `
                <table class="table table-dark-custom table-sm mb-0">
                    <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Username</th><th scope="col">Last Login</th><th scope="col" class="text-end">Actions</th></tr></thead>
                    <tbody>
                        ${admins.map(a => `
                            <tr>
                                <td>${this.esc(a.full_name)}${a.id === this.user.id ? ' <span class="badge bg-info ms-1">You</span>' : ''}</td>
                                <td class="small">${this.esc(a.email)}</td>
                                <td class="small">${this.esc(a.platform_admin_username || '—')}</td>
                                <td class="small text-muted">${a.last_login_at ? new Date(a.last_login_at).toLocaleString() : 'Never'}</td>
                                <td class="text-end">
                                    <button class="btn btn-sm btn-outline-info" data-act="reset" data-id="${a.id}" title="Send password reset"><i class="bi bi-envelope-paper"></i></button>
                                    ${a.id === this.user.id ? '' : `<button class="btn btn-sm btn-outline-danger" data-act="revoke" data-id="${a.id}" title="Revoke admin"><i class="bi bi-shield-x"></i></button>`}
                                </td>
                            </tr>
                        `).join('') || '<tr><td colspan="5" class="text-center text-muted p-3">No platform admins.</td></tr>'}
                    </tbody>
                </table>`;

            wrap.querySelectorAll('button[data-act]').forEach(btn => {
                btn.addEventListener('click', async () => {
                    const id  = Number.parseInt(/** @type {HTMLElement} */ (btn).dataset.id);
                    const act = /** @type {HTMLElement} */ (btn).dataset.act;
                    if (act === 'revoke' && !globalThis.confirm('Revoke platform admin access? They will no longer be able to log in here.')) return;

                    const ep = act === 'revoke' ? 'revoke_platform_admin' : 'reset_platform_admin_password';
                    const r  = await this.api(ep, { admin_id: id }, 'POST');
                    if (r?.status === 'success') {
                        if (r.reset_url) globalThis.prompt('Reset URL (copy now):', r.reset_url);
                        this.toast(r.message, 'success');
                        load();
                    } else {
                        this.toast(r?.message || 'Failed', 'danger');
                    }
                });
            });
        };

        document.getElementById('add-admin-btn').addEventListener('click', () => {
            document.getElementById('add-admin-form').classList.toggle('d-none');
        });
        document.getElementById('newadm-cancel').addEventListener('click', () => {
            document.getElementById('add-admin-form').classList.add('d-none');
        });
        document.getElementById('newadm-submit').addEventListener('click', async () => {
            const r = await this.api('create_platform_admin', {
                full_name: /** @type {HTMLInputElement} */ (document.getElementById('newadm-name')).value.trim(),
                email:     /** @type {HTMLInputElement} */ (document.getElementById('newadm-email')).value.trim(),
                username:  /** @type {HTMLInputElement} */ (document.getElementById('newadm-username')).value.trim(),
                password:  /** @type {HTMLInputElement} */ (document.getElementById('newadm-password')).value,
            }, 'POST');
            if (r?.status === 'success') {
                this.toast(r.message, 'success');
                document.getElementById('add-admin-form').classList.add('d-none');
                load();
            } else {
                this.toast(r?.message || 'Failed', 'danger');
            }
        });

        await load();
    },

    // ── Audit Log ────────────────────────────────────────────────────────────
    async renderAuditLog(container, token = this.navToken) {
        container.innerHTML = `
            <div class="topbar">
                <h4 class="mb-0"><i class="bi bi-journal-text me-2"></i>Audit Log</h4>
                <button class="btn btn-sm btn-outline-secondary" id="audit-refresh"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-6">
                    <input type="text" class="form-control form-control-sm" id="audit-search" placeholder="Search summary, admin, or tenant...">
                </div>
                <div class="col-md-4">
                    <select class="form-select form-select-sm" id="audit-action-filter">
                        <option value="">All actions</option>
                    </select>
                </div>
            </div>
            <div class="card bg-dark border-secondary">
                <div class="card-body p-0" id="audit-body">
                    <div class="text-center p-4"><div class="spinner-border"></div></div>
                </div>
            </div>
        `;

        const load = async () => {
            const search = /** @type {HTMLInputElement} */ (document.getElementById('audit-search'))?.value || '';
            const action = /** @type {HTMLSelectElement} */ (document.getElementById('audit-action-filter'))?.value || '';
            const res = await this.api('get_audit_log', { limit: 200, search, action });
            if (!this.isNavCurrent(token)) return;
            const body = document.getElementById('audit-body');
            if (res?.status !== 'success') {
                body.innerHTML = '<div class="p-3 text-danger">Failed to load audit log.</div>';
                return;
            }
            const rows = res.data || [];
            const actionSelect = /** @type {HTMLSelectElement} */ (document.getElementById('audit-action-filter'));
            if (actionSelect && actionSelect.options.length <= 1) {
                const actions = [...new Set(rows.map(a => a.action).filter(Boolean))].sort();
                for (const name of actions) {
                    const opt = document.createElement('option');
                    opt.value = name;
                    opt.textContent = name;
                    actionSelect.appendChild(opt);
                }
            }
            body.innerHTML = `
                <table class="table table-dark-custom table-sm mb-0">
                    <thead><tr><th scope="col">When</th><th scope="col">Admin</th><th scope="col">Action</th><th scope="col">Tenant</th><th scope="col">Summary</th><th scope="col">IP</th></tr></thead>
                    <tbody>
                        ${rows.map(a => `
                            <tr>
                                <td class="small">${new Date(a.created_at).toLocaleString()}</td>
                                <td class="small">${this.esc(a.admin_name)}</td>
                                <td><span class="badge bg-secondary">${this.esc(a.action)}</span></td>
                                <td class="small">${a.tenant_id ? `<a href="#tenant/${a.tenant_id}" class="text-info">${this.esc(a.tenant_name || '#' + a.tenant_id)}</a>` : '—'}</td>
                                <td class="small">${this.esc(a.summary)}</td>
                                <td class="small text-muted">${this.esc(a.ip_address || '—')}</td>
                            </tr>
                        `).join('') || '<tr><td colspan="6" class="text-center text-muted p-3">No audit entries.</td></tr>'}
                    </tbody>
                </table>`;
        };

        let debounce;
        document.getElementById('audit-search')?.addEventListener('input', () => {
            clearTimeout(debounce);
            debounce = setTimeout(load, 350);
        });
        document.getElementById('audit-action-filter')?.addEventListener('change', load);
        document.getElementById('audit-refresh').addEventListener('click', load);
        await load();
    },

    // ── Toast helper ─────────────────────────────────────────────────────────
    toast(msg, type = 'info') {
        let zone = document.getElementById('toast-zone');
        if (!zone) {
            zone = document.createElement('div');
            zone.id = 'toast-zone';
            zone.style.cssText = 'position:fixed;top:1rem;right:1rem;z-index:1090;max-width:360px;';
            document.body.appendChild(zone);
        }
        const el = document.createElement('div');
        el.className = `alert alert-${type} shadow-sm small mb-2`;
        el.style.cssText = 'animation: fadeIn .2s;';
        el.innerHTML = `<i class="bi bi-${type === 'success' ? 'check-circle' : type === 'danger' ? 'exclamation-circle' : 'info-circle'} me-1"></i>${this.esc(msg)}`;
        zone.appendChild(el);
        setTimeout(() => { el.style.opacity = '0'; el.style.transition = 'opacity .3s'; }, 4000);
        setTimeout(() => el.remove(), 4500);
    },

    // ── Helpers ───────────────────────────────────────────────────────────────
    esc(str) {
        if (str == null) return '';
        const div = document.createElement('div');
        div.textContent = String(str);
        return div.innerHTML;
    },

    trialBadge(t, verbose = false) {
        const days = t.trial_days_remaining;
        if (days == null || (t.plan !== 'trial' && t.sub_status !== 'trialing')) {
            return '';
        }
        if (days < 0) {
            const label = verbose ? `Trial expired ${Math.abs(days)}d ago` : `expired ${Math.abs(days)}d`;
            return `<span class="badge bg-danger ms-1" title="Trial ended ${this.esc(t.trial_ends_at || '')}">${label}</span>`;
        }
        const tone = days <= 3 ? 'bg-danger' : days <= 7 ? 'bg-warning text-dark' : 'bg-secondary';
        const label = verbose ? `Trial: ${days}d left` : `${days}d`;
        return `<span class="badge ${tone} ms-1" title="Trial days remaining">${label}</span>`;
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

    formatRelativeTime(dateStr) {
        if (!dateStr) return 'Never';
        const then = new Date(dateStr).getTime();
        if (Number.isNaN(then)) return '—';
        const diffSec = Math.round((Date.now() - then) / 1000);
        if (diffSec < 60) return 'just now';
        if (diffSec < 3600) return Math.floor(diffSec / 60) + 'm ago';
        if (diffSec < 86400) return Math.floor(diffSec / 3600) + 'h ago';
        if (diffSec < 2592000) return Math.floor(diffSec / 86400) + 'd ago';
        if (diffSec < 31536000) return Math.floor(diffSec / 2592000) + 'mo ago';
        return Math.floor(diffSec / 31536000) + 'y ago';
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

    bindGuideHelp() {
        document.querySelectorAll('.guide-help-btn').forEach((btn) => {
            if (btn.dataset.gtBound) return;
            btn.dataset.gtBound = '1';
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                this.showGuideTip(btn, {
                    title: btn.getAttribute('data-guide-title') || '',
                    text: btn.getAttribute('data-guide') || '',
                });
            });
        });
    },

    hideGuideTip() {
        document.querySelectorAll('.guide-tip-target').forEach((el) => el.classList.remove('guide-tip-target'));
        this._guideTip?.remove();
        this._guideTip = null;
    },

    showGuideTip(target, opts = {}) {
        const el = typeof target === 'string' ? document.querySelector(target) : target;
        if (!el) return;
        this.hideGuideTip();
        el.classList.add('guide-tip-target');
        const tip = document.createElement('div');
        tip.className = 'guide-tip';
        tip.setAttribute('role', 'dialog');
        const title = opts.title ? `<div class="guide-tip-title">${this.esc(opts.title)}</div>` : '';
        const step = (opts.step && opts.total) ? `<span class="guide-tip-step">${opts.step} of ${opts.total}</span>` : '';
        const actions = opts.tour
            ? `<div class="guide-tip-actions"><button type="button" class="btn btn-sm btn-outline-light" data-gt="skip">Skip</button><button type="button" class="btn btn-sm btn-warning" data-gt="next">${opts.step >= opts.total ? 'Done' : 'Next'}</button></div>`
            : '';
        tip.innerHTML = `<div class="guide-tip-row"><span class="guide-tip-icon" aria-hidden="true">!</span><div>${title}<p class="guide-tip-text mb-0">${this.esc(opts.text || '')}</p>${step}${actions}</div></div><span class="guide-tip-caret"></span>`;
        document.body.appendChild(tip);
        this._guideTip = tip;
        const r = el.getBoundingClientRect();
        requestAnimationFrame(() => {
            const t = tip.getBoundingClientRect();
            let top = r.bottom + 12;
            let left = Math.max(12, Math.min(r.left + r.width / 2 - t.width / 2, window.innerWidth - t.width - 12));
            let caretTop = -5;
            if (top + t.height > window.innerHeight - 8) {
                top = r.top - t.height - 12;
                caretTop = t.height - 5;
            }
            tip.style.top = `${Math.max(8, top)}px`;
            tip.style.left = `${left}px`;
            const caret = tip.querySelector('.guide-tip-caret');
            if (caret) {
                caret.style.top = `${caretTop}px`;
                caret.style.left = `${Math.max(12, Math.min(r.left + r.width / 2 - left - 5, t.width - 18))}px`;
            }
        });
        tip.querySelector('[data-gt="next"]')?.addEventListener('click', () => opts.onNext?.());
        tip.querySelector('[data-gt="skip"]')?.addEventListener('click', () => opts.onSkip?.());
        if (!opts.tour) {
            const dismiss = (ev) => {
                if (tip.contains(ev.target) || el.contains(ev.target)) return;
                this.hideGuideTip();
                document.removeEventListener('click', dismiss, true);
            };
            setTimeout(() => document.addEventListener('click', dismiss, true), 0);
        }
    },

    maybeStartAdminGuide(page) {
        const key = `admin_guide_${page}`;
        if (localStorage.getItem(key)) return;
        const steps = page === 'login' ? [
            { sel: '#login-username', title: 'Username', text: 'This is the platform admin username, not an HOA officer login.' },
            { sel: '#login-password', title: 'Password', text: 'Use Forgot password if you need a reset link sent to the verified admin email.' },
        ] : [];
        const resolved = steps.map((s) => ({ ...s, el: document.querySelector(s.sel) })).filter((s) => s.el);
        if (!resolved.length) return;
        let i = 0;
        const show = () => {
            this.showGuideTip(resolved[i].el, {
                title: resolved[i].title,
                text: resolved[i].text,
                step: i + 1,
                total: resolved.length,
                tour: true,
                onNext: () => {
                    i += 1;
                    if (i >= resolved.length) {
                        localStorage.setItem(key, '1');
                        this.hideGuideTip();
                        return;
                    }
                    show();
                },
                onSkip: () => {
                    localStorage.setItem(key, '1');
                    this.hideGuideTip();
                },
            });
        };
        setTimeout(show, 400);
    },
};

// Boot
document.addEventListener('DOMContentLoaded', () => PlatformAdmin.init());
