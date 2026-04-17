/**
 * saas_app.js — HOA PH SaaS Frontend
 *
 * Phase 3a: State management, rendering, and client-side validation.
 * Phase 3b: API wiring (all SaasApp.api* methods are stubs here).
 *
 * Routes: #register | #login | #dashboard | #verify | #resend | (default = marketing)
 */

const SaasApp = (() => {
    'use strict';

    // ─── State ───────────────────────────────────────────────────────────────
    const state = {
        user:      null,   // { id, full_name, email, role, hoa_name, tenant_status, instance_url }
        tenant:    null,   // { id, hoa_name, slug, plan, status, instance_url, created_at }
        csrfToken: null,
        page:      null,
    };

    // ─── Utilities ───────────────────────────────────────────────────────────

    /** Escape user-supplied strings before inserting into the DOM. */
    function sanitizeHTML(str) {
        if (str == null) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#x27;');
    }

    /** Show a dismissible Bootstrap toast. */
    function showToast(message, type = 'success') {
        let container = document.getElementById('saas-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'saas-toast-container';
            container.style.cssText = 'position:fixed;top:1.2rem;right:1.2rem;z-index:9999;min-width:280px';
            document.body.appendChild(container);
        }
        const bg = type === 'success' ? 'bg-success' : type === 'warning' ? 'bg-warning text-dark' : 'bg-danger';
        const id = 'toast-' + Date.now();
        container.insertAdjacentHTML('beforeend', `
            <div id="${id}" class="toast align-items-center text-white ${bg} border-0 mb-2" role="alert">
                <div class="d-flex">
                    <div class="toast-body">${sanitizeHTML(message)}</div>
                    <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
                </div>
            </div>`);
        const el = document.getElementById(id);
        const toast = new bootstrap.Toast(el, { delay: 4000 });
        toast.show();
        el.addEventListener('hidden.bs.toast', () => el.remove());
    }

    /** Toggle a submit button's loading state. */
    function setLoading(btn, loading) {
        if (!btn) return;
        if (loading) {
            btn.dataset.originalText = btn.innerHTML;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Please wait…';
            btn.disabled = true;
        } else {
            btn.innerHTML = btn.dataset.originalText || 'Submit';
            btn.disabled = false;
        }
    }

    /** Show an inline field error beneath an input. */
    function showFieldError(inputId, message) {
        const input = document.getElementById(inputId);
        if (!input) return;
        input.classList.add('is-invalid');
        let fb = input.nextElementSibling;
        if (!fb || !fb.classList.contains('invalid-feedback')) {
            fb = document.createElement('div');
            fb.className = 'invalid-feedback';
            input.after(fb);
        }
        fb.textContent = message;
    }

    /** Clear all validation states in a form. */
    function clearErrors(form) {
        if (!form) return;
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        form.querySelectorAll('.invalid-feedback').forEach(el => el.remove());
        const alert = form.querySelector('.form-alert');
        if (alert) alert.remove();
    }

    /** Show a full-form error banner. */
    function showFormAlert(form, message, type = 'danger') {
        clearErrors(form);
        const div = document.createElement('div');
        div.className = `alert alert-${type} form-alert mt-3`;
        div.textContent = message;
        form.prepend(div);
    }

    // ─── Router ──────────────────────────────────────────────────────────────

    const SPA_ROUTES = new Set(['register', 'login', 'dashboard', 'verify', 'resend']);
    const appEl = () => document.getElementById('saas-app');
    const marketingEl = () => document.getElementById('marketing-content');

    function navigate(hash) {
        window.location.hash = hash;
    }

    function showSpaView() {
        const app = appEl();
        const mkt = marketingEl();
        if (app) app.style.display = 'block';
        if (mkt) mkt.style.display = 'none';
    }

    function showMarketingView() {
        const app = appEl();
        const mkt = marketingEl();
        if (app) app.style.display = 'none';
        if (mkt) mkt.style.display = 'block';
    }

    function route() {
        const raw   = window.location.hash.replace('#', '').split('?')[0];
        const query = Object.fromEntries(new URLSearchParams(window.location.hash.split('?')[1] || ''));
        const page  = raw || 'home';
        state.page  = page;

        if (!SPA_ROUTES.has(page)) {
            showMarketingView();
            return;
        }

        showSpaView();
        const container = appEl();
        if (!container) return;
        container.innerHTML = '';

        switch (page) {
            case 'register':  renderRegisterPage(container); break;
            case 'login':     renderLoginPage(container);    break;
            case 'dashboard': renderDashboardPage(container); break;
            case 'verify':    renderVerifyPage(container, query.token || ''); break;
            case 'resend':    renderResendPage(container);   break;
        }
    }

    function init() {
        window.addEventListener('hashchange', route);
        route();
    }

    // ─── Shared card wrapper ─────────────────────────────────────────────────

    function renderAuthCard(container, titleHTML, bodyHTML, footerHTML = '') {
        container.innerHTML = `
        <div class="saas-auth-bg">
            <div class="container">
                <div class="row justify-content-center">
                    <div class="col-12 col-sm-10 col-md-8 col-lg-5">
                        <div class="saas-auth-brand mb-3 text-center">
                            <a href="#" class="text-decoration-none">
                                <i class="bi bi-buildings"></i> <strong>HOA PH</strong>
                            </a>
                        </div>
                        <div class="card shadow-lg border-0">
                            <div class="card-body p-4 p-md-5">
                                <h4 class="fw-bold mb-1">${titleHTML}</h4>
                                ${bodyHTML}
                            </div>
                            ${footerHTML ? `<div class="card-footer text-center text-muted py-3">${footerHTML}</div>` : ''}
                        </div>
                    </div>
                </div>
            </div>
        </div>`;
    }

    // ─── Register page ────────────────────────────────────────────────────────

    function validateRegisterForm(data) {
        const errors = {};
        if (!data.hoa_name || data.hoa_name.trim().length < 3)
            errors.hoa_name = 'HOA / association name must be at least 3 characters.';
        if (data.hoa_name && data.hoa_name.trim().length > 200)
            errors.hoa_name = 'Name must be 200 characters or fewer.';

        if (!data.full_name || data.full_name.trim().length < 2)
            errors.full_name = 'Please enter your full name.';
        if (data.full_name && data.full_name.trim().length > 200)
            errors.full_name = 'Name must be 200 characters or fewer.';

        const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        if (!data.email || !emailRe.test(data.email))
            errors.email = 'Please enter a valid email address.';

        if (!data.password || data.password.length < 8)
            errors.password = 'Password must be at least 8 characters.';

        if (!data.confirm_password || data.password !== data.confirm_password)
            errors.confirm_password = 'Passwords do not match.';

        return { valid: Object.keys(errors).length === 0, errors };
    }

    function renderRegisterPage(container) {
        const body = `
            <p class="text-muted mb-4">Create your HOA management account — it's free to start.</p>
            <form id="register-form" novalidate>
                <div class="mb-3">
                    <label for="reg-hoa-name" class="form-label fw-semibold">
                        <i class="bi bi-building me-1 text-primary"></i>HOA / Association Name
                    </label>
                    <input type="text" id="reg-hoa-name" class="form-control form-control-lg"
                           placeholder="e.g. Riverside Village HOA" maxlength="200" autocomplete="organization">
                </div>
                <div class="mb-3">
                    <label for="reg-full-name" class="form-label fw-semibold">
                        <i class="bi bi-person me-1 text-primary"></i>Your Full Name
                    </label>
                    <input type="text" id="reg-full-name" class="form-control form-control-lg"
                           placeholder="e.g. Juan dela Cruz" maxlength="200" autocomplete="name">
                </div>
                <div class="mb-3">
                    <label for="reg-email" class="form-label fw-semibold">
                        <i class="bi bi-envelope me-1 text-primary"></i>Email Address
                    </label>
                    <input type="email" id="reg-email" class="form-control form-control-lg"
                           placeholder="you@example.com" maxlength="255" autocomplete="email">
                </div>
                <div class="mb-3">
                    <label for="reg-password" class="form-label fw-semibold">
                        <i class="bi bi-lock me-1 text-primary"></i>Password
                    </label>
                    <div class="input-group">
                        <input type="password" id="reg-password" class="form-control form-control-lg"
                               placeholder="At least 8 characters" maxlength="128" autocomplete="new-password">
                        <button type="button" class="btn btn-outline-secondary" id="toggle-reg-pass">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                    <div class="password-strength mt-2" id="reg-pw-strength" style="display:none">
                        <div class="progress" style="height:4px">
                            <div class="progress-bar" id="reg-pw-bar" style="width:0%"></div>
                        </div>
                        <small id="reg-pw-label" class="text-muted"></small>
                    </div>
                </div>
                <div class="mb-4">
                    <label for="reg-confirm" class="form-label fw-semibold">
                        <i class="bi bi-lock-fill me-1 text-primary"></i>Confirm Password
                    </label>
                    <input type="password" id="reg-confirm" class="form-control form-control-lg"
                           placeholder="Repeat your password" maxlength="128" autocomplete="new-password">
                </div>
                <button type="submit" id="reg-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                    Create My HOA Account <i class="bi bi-arrow-right ms-1"></i>
                </button>
            </form>`;

        const footer = `Already have an account? <a href="#login" class="text-primary fw-semibold">Log in</a>`;

        renderAuthCard(container, 'Get Started — Free Trial', body, footer);

        const form = document.getElementById('register-form');
        bindRegisterForm(form);
    }

    function bindRegisterForm(form) {
        // Password visibility toggle
        document.getElementById('toggle-reg-pass')?.addEventListener('click', () => {
            const inp = document.getElementById('reg-password');
            const icon = document.querySelector('#toggle-reg-pass i');
            inp.type = inp.type === 'password' ? 'text' : 'password';
            icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
        });

        // Password strength meter
        document.getElementById('reg-password')?.addEventListener('input', function () {
            const val = this.value;
            const bar = document.getElementById('reg-pw-bar');
            const lbl = document.getElementById('reg-pw-label');
            const wrap = document.getElementById('reg-pw-strength');
            if (!val) { wrap.style.display = 'none'; return; }
            wrap.style.display = 'block';
            let score = 0;
            if (val.length >= 8) score++;
            if (/[A-Z]/.test(val)) score++;
            if (/[0-9]/.test(val)) score++;
            if (/[^A-Za-z0-9]/.test(val)) score++;
            const levels = [
                { pct: 25, cls: 'bg-danger',  text: 'Weak' },
                { pct: 50, cls: 'bg-warning',  text: 'Fair' },
                { pct: 75, cls: 'bg-info',     text: 'Good' },
                { pct: 100, cls: 'bg-success', text: 'Strong' },
            ];
            const lvl = levels[score - 1] || levels[0];
            bar.style.width = lvl.pct + '%';
            bar.className = 'progress-bar ' + lvl.cls;
            lbl.textContent = lvl.text;
        });

        // Real-time confirm password match
        document.getElementById('reg-confirm')?.addEventListener('input', function () {
            const pw = document.getElementById('reg-password')?.value || '';
            if (this.value && this.value !== pw) {
                this.classList.add('is-invalid');
            } else {
                this.classList.remove('is-invalid');
            }
        });

        // Submit
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearErrors(form);

            const data = {
                hoa_name:         document.getElementById('reg-hoa-name')?.value.trim() || '',
                full_name:        document.getElementById('reg-full-name')?.value.trim() || '',
                email:            document.getElementById('reg-email')?.value.trim().toLowerCase() || '',
                password:         document.getElementById('reg-password')?.value || '',
                confirm_password: document.getElementById('reg-confirm')?.value || '',
            };

            const { valid, errors } = validateRegisterForm(data);
            if (!valid) {
                if (errors.hoa_name)        showFieldError('reg-hoa-name', errors.hoa_name);
                if (errors.full_name)       showFieldError('reg-full-name', errors.full_name);
                if (errors.email)           showFieldError('reg-email', errors.email);
                if (errors.password)        showFieldError('reg-password', errors.password);
                if (errors.confirm_password) showFieldError('reg-confirm', errors.confirm_password);
                return;
            }

            const btn = document.getElementById('reg-submit');
            setLoading(btn, true);

            // Phase 3b: replace stub with real API call
            const result = await apiRegister({
                hoa_name:  data.hoa_name,
                full_name: data.full_name,
                email:     data.email,
                password:  data.password,
            });

            setLoading(btn, false);

            if (result?.status === 'success') {
                renderRegisterSuccess(appEl(), sanitizeHTML(data.email));
            } else {
                showFormAlert(form, result?.message || 'Registration failed. Please try again.');
            }
        });
    }

    function renderRegisterSuccess(container, safeEmail) {
        renderAuthCard(container,
            '<i class="bi bi-envelope-check text-success me-2"></i>Check Your Email',
            `<p class="text-muted mb-3">
                We've sent a verification link to <strong>${safeEmail}</strong>.
                Click the link in the email to activate your HOA account.
             </p>
             <div class="alert alert-info mb-3">
                 <i class="bi bi-info-circle me-1"></i>
                 Didn't receive it? Check your spam folder or
                 <a href="#resend" class="alert-link">request a new link</a>.
             </div>
             <a href="#login" class="btn btn-outline-primary w-100">Back to Login</a>`,
        );
    }

    // ─── Login page ──────────────────────────────────────────────────────────

    function validateLoginForm(data) {
        const errors = {};
        const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        if (!data.email || !emailRe.test(data.email))
            errors.email = 'Please enter a valid email address.';
        if (!data.password || data.password.length < 1)
            errors.password = 'Password is required.';
        return { valid: Object.keys(errors).length === 0, errors };
    }

    function renderLoginPage(container) {
        const body = `
            <p class="text-muted mb-4">Welcome back. Sign in to your HOA PH account.</p>
            <form id="login-form" novalidate>
                <div class="mb-3">
                    <label for="login-email" class="form-label fw-semibold">
                        <i class="bi bi-envelope me-1 text-primary"></i>Email Address
                    </label>
                    <input type="email" id="login-email" class="form-control form-control-lg"
                           placeholder="you@example.com" autocomplete="email">
                </div>
                <div class="mb-4">
                    <label for="login-password" class="form-label fw-semibold">
                        <i class="bi bi-lock me-1 text-primary"></i>Password
                    </label>
                    <div class="input-group">
                        <input type="password" id="login-password" class="form-control form-control-lg"
                               placeholder="Your password" autocomplete="current-password">
                        <button type="button" class="btn btn-outline-secondary" id="toggle-login-pass">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>
                <div id="login-not-verified" class="alert alert-warning d-none mb-3">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    Your email is not yet verified.
                    <a href="#resend" class="alert-link ms-1">Resend verification link</a>
                </div>
                <button type="submit" id="login-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                    Log In <i class="bi bi-arrow-right ms-1"></i>
                </button>
            </form>`;

        const footer = `Don't have an account? <a href="#register" class="text-primary fw-semibold">Get started free</a>`;

        renderAuthCard(container, 'Log In to HOA PH', body, footer);

        bindLoginForm(document.getElementById('login-form'));
    }

    function bindLoginForm(form) {
        document.getElementById('toggle-login-pass')?.addEventListener('click', () => {
            const inp  = document.getElementById('login-password');
            const icon = document.querySelector('#toggle-login-pass i');
            inp.type   = inp.type === 'password' ? 'text' : 'password';
            icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearErrors(form);
            document.getElementById('login-not-verified')?.classList.add('d-none');

            const data = {
                email:    document.getElementById('login-email')?.value.trim().toLowerCase() || '',
                password: document.getElementById('login-password')?.value || '',
            };

            const { valid, errors } = validateLoginForm(data);
            if (!valid) {
                if (errors.email)    showFieldError('login-email', errors.email);
                if (errors.password) showFieldError('login-password', errors.password);
                return;
            }

            const btn = document.getElementById('login-submit');
            setLoading(btn, true);

            // Phase 3b: replace stub with real API call
            const result = await apiLogin(data);

            setLoading(btn, false);

            if (result?.status === 'success') {
                state.user      = result.user;
                state.csrfToken = result.csrf_token;
                navigate('dashboard');
            } else if (result?.code === 'email_not_verified') {
                document.getElementById('login-not-verified')?.classList.remove('d-none');
            } else {
                showFormAlert(form, result?.message || 'Invalid email or password.');
            }
        });
    }

    // ─── Verify email page ────────────────────────────────────────────────────

    function renderVerifyPage(container, token) {
        if (!token) {
            renderAuthCard(container,
                '<i class="bi bi-x-circle text-danger me-2"></i>Invalid Link',
                `<p class="text-muted">This verification link is missing a token. Please use the link from your email.</p>
                 <a href="#resend" class="btn btn-outline-primary w-100 mt-3">Request a New Link</a>`
            );
            return;
        }

        // Show loading state while Phase 3b performs the actual verify call
        renderAuthCard(container,
            '<i class="bi bi-envelope-check text-primary me-2"></i>Verifying Your Email…',
            `<div class="text-center py-3">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="text-muted mt-3 mb-0">Verifying your email address, please wait.</p>
             </div>`,
        );

        // Phase 3b: call apiVerify(token) and render result
        apiVerify(token).then(result => {
            if (result?.status === 'success' && result?.code === 'active') {
                renderAuthCard(container,
                    '<i class="bi bi-check-circle-fill text-success me-2"></i>Email Verified!',
                    `<p class="text-muted mb-4">Your email has been verified and your HOA instance is ready.</p>
                     <a href="#login" class="btn btn-primary btn-lg w-100 fw-semibold">
                         Log In Now <i class="bi bi-arrow-right ms-1"></i>
                     </a>`
                );
            } else if (result?.code === 'provisioning') {
                renderAuthCard(container,
                    '<i class="bi bi-gear-wide-connected text-primary me-2"></i>Setting Up Your HOA…',
                    `<p class="text-muted mb-4">Email verified! Your HOA instance is being provisioned and will be ready shortly. You'll receive an email once it's live.</p>
                     <a href="#login" class="btn btn-outline-primary w-100">Check Back Later</a>`
                );
            } else if (result?.code === 'token_expired') {
                renderAuthCard(container,
                    '<i class="bi bi-clock-history text-warning me-2"></i>Link Expired',
                    `<p class="text-muted mb-3">This verification link has expired.</p>
                     <a href="#resend" class="btn btn-primary btn-lg w-100">Get a New Link</a>`
                );
            } else {
                renderAuthCard(container,
                    '<i class="bi bi-x-circle text-danger me-2"></i>Verification Failed',
                    `<p class="text-muted mb-3">${sanitizeHTML(result?.message || 'Could not verify your email. The link may have already been used.')}</p>
                     <a href="#resend" class="btn btn-outline-primary w-100">Request a New Link</a>`
                );
            }
        });
    }

    // ─── Resend verification page ─────────────────────────────────────────────

    function renderResendPage(container) {
        const body = `
            <p class="text-muted mb-4">Enter your email address and we'll send you a fresh verification link.</p>
            <form id="resend-form" novalidate>
                <div class="mb-4">
                    <label for="resend-email" class="form-label fw-semibold">
                        <i class="bi bi-envelope me-1 text-primary"></i>Email Address
                    </label>
                    <input type="email" id="resend-email" class="form-control form-control-lg"
                           placeholder="you@example.com" autocomplete="email">
                </div>
                <button type="submit" id="resend-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                    Send Verification Link <i class="bi bi-send ms-1"></i>
                </button>
            </form>`;

        renderAuthCard(container, 'Resend Verification Email', body,
            `<a href="#login" class="text-primary fw-semibold">Back to Login</a>`);

        document.getElementById('resend-form')?.addEventListener('submit', async (e) => {
            e.preventDefault();
            const form  = e.currentTarget;
            clearErrors(form);
            const email = document.getElementById('resend-email')?.value.trim().toLowerCase() || '';
            const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRe.test(email)) {
                showFieldError('resend-email', 'Please enter a valid email address.');
                return;
            }
            const btn = document.getElementById('resend-submit');
            setLoading(btn, true);
            // Phase 3b: real API call
            await apiResend(email);
            setLoading(btn, false);
            // Always show the generic message (anti-enumeration)
            form.innerHTML = `
                <div class="alert alert-success">
                    <i class="bi bi-check-circle me-1"></i>
                    If an unverified account exists for that email, a new link has been sent.
                    Check your inbox (and spam folder).
                </div>
                <a href="#login" class="btn btn-outline-primary w-100 mt-2">Back to Login</a>`;
        });
    }

    // ─── Dashboard page ───────────────────────────────────────────────────────

    const STATUS_CONFIG = {
        pending_verification: {
            icon:    'bi-envelope-exclamation',
            color:   'warning',
            label:   'Awaiting Email Verification',
            message: 'Check your inbox and click the verification link to activate your account.',
            action:  `<a href="#resend" class="btn btn-warning">Resend Verification Email</a>`,
        },
        pending_provisioning: {
            icon:    'bi-gear-wide-connected',
            color:   'info',
            label:   'Setting Up Your HOA System…',
            message: 'Your HOA instance is being provisioned. This usually takes less than a minute.',
            action:  `<button class="btn btn-outline-info" onclick="window.location.reload()">
                          <i class="bi bi-arrow-clockwise me-1"></i>Refresh Status
                      </button>`,
        },
        active: {
            icon:    'bi-check-circle-fill',
            color:   'success',
            label:   'Active',
            message: 'Your HOA management system is live and ready to use.',
            action:  null,   // replaced dynamically with the instance_url button
        },
        suspended: {
            icon:    'bi-slash-circle',
            color:   'danger',
            label:   'Account Suspended',
            message: 'Your account has been suspended. Please contact support.',
            action:  null,
        },
        cancelled: {
            icon:    'bi-x-circle',
            color:   'secondary',
            label:   'Cancelled',
            message: 'This account has been cancelled.',
            action:  null,
        },
    };

    function renderDashboardPage(container) {
        // Phase 3b will populate state.user/tenant via apiGetDashboard()
        // Phase 3a: show placeholder layout or "loading" state
        const user   = state.user;
        const tenant = state.tenant;

        if (!user) {
            // Not yet populated (Phase 3a placeholder)
            container.innerHTML = `
            <div class="saas-auth-bg">
                <div class="container py-5 text-center">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Loading dashboard…</span>
                    </div>
                    <p class="text-muted mt-3">Loading your dashboard…</p>
                </div>
            </div>`;
            // Phase 3b: call apiGetDashboard() then re-render
            apiGetDashboard().then(result => {
                if (result?.status === 'success') {
                    state.user      = result.data.user;
                    state.tenant    = result.data.tenant;
                    state.csrfToken = result.data.csrf_token;
                    renderDashboardPage(container);
                } else {
                    // Not authenticated — redirect to login
                    navigate('login');
                }
            });
            return;
        }

        const status   = tenant?.status || 'pending_verification';
        const cfg      = STATUS_CONFIG[status] || STATUS_CONFIG['pending_verification'];
        const safeName = sanitizeHTML(user.full_name);
        const safeHoa  = sanitizeHTML(tenant?.hoa_name || '');
        const safePlan = sanitizeHTML(tenant?.plan || 'trial');

        let actionHTML = cfg.action || '';
        if (status === 'active' && tenant?.instance_url) {
            const safeUrl = sanitizeHTML(tenant.instance_url);
            const safeLogin = sanitizeHTML(tenant.admin_login || user.email);
            actionHTML = `
                <div class="alert alert-info border-0 mb-3">
                    <h6 class="fw-semibold mb-2"><i class="bi bi-key me-1"></i>Your HOA Login Credentials</h6>
                    <div class="d-flex flex-column gap-1 small">
                        <div><strong>URL:</strong> <a href="${safeUrl}" target="_blank" rel="noopener">${safeUrl}</a></div>
                        <div><strong>Username:</strong> <code>${safeLogin}</code></div>
                        <div><strong>Password:</strong> Same as your HOA PH account password</div>
                    </div>
                </div>
                <a href="${safeUrl}" class="btn btn-success btn-lg fw-semibold" target="_blank" rel="noopener">
                    <i class="bi bi-box-arrow-up-right me-2"></i>Open My HOA System
                </a>`;
        }

        container.innerHTML = `
        <div class="saas-dashboard-bg">
            <nav class="navbar navbar-expand-lg saas-dash-nav">
                <div class="container">
                    <a class="navbar-brand fw-bold text-dark" href="#">
                        <i class="bi bi-buildings me-1 text-primary"></i> HOA PH
                    </a>
                    <div class="ms-auto d-flex align-items-center gap-3">
                        <span class="d-none d-md-block text-muted small">
                            <i class="bi bi-person-circle me-1"></i>${safeName}
                        </span>
                        <button class="btn btn-sm btn-outline-secondary" id="dash-logout-btn">
                            <i class="bi bi-box-arrow-right me-1"></i>Log Out
                        </button>
                    </div>
                </div>
            </nav>

            <div class="container py-4 py-md-5">
                <!-- Welcome -->
                <div class="mb-4">
                    <h4 class="fw-bold mb-1">Welcome back, ${safeName} 👋</h4>
                    <p class="text-muted mb-0">Managing <strong>${safeHoa}</strong> &mdash; ${safePlan} plan</p>
                </div>

                <!-- Status card -->
                <div class="card border-0 shadow-sm mb-4">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <div class="saas-status-icon text-${cfg.color}">
                                <i class="bi ${cfg.icon} fs-2"></i>
                            </div>
                            <div>
                                <div class="fw-semibold">${sanitizeHTML(cfg.label)}</div>
                                <div class="text-muted small">${sanitizeHTML(cfg.message)}</div>
                            </div>
                        </div>
                        ${actionHTML}
                    </div>
                </div>

                <!-- Account info cards -->
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-body p-4">
                                <h6 class="fw-semibold text-muted text-uppercase small mb-3">
                                    <i class="bi bi-person me-1"></i>Account Details
                                </h6>
                                <dl class="mb-0 saas-dl">
                                    <dt>Name</dt>   <dd>${safeName}</dd>
                                    <dt>Email</dt>  <dd>${sanitizeHTML(user.email)}</dd>
                                    <dt>Role</dt>   <dd class="text-capitalize">${sanitizeHTML(user.role)}</dd>
                                </dl>
                            </div>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <div class="card border-0 shadow-sm h-100">
                            <div class="card-body p-4">
                                <h6 class="fw-semibold text-muted text-uppercase small mb-3">
                                    <i class="bi bi-building me-1"></i>HOA Instance
                                </h6>
                                <dl class="mb-0 saas-dl">
                                    <dt>Name</dt>   <dd>${safeHoa}</dd>
                                    <dt>Plan</dt>   <dd class="text-capitalize">${safePlan}</dd>
                                    <dt>Member since</dt>
                                    <dd>${tenant?.created_at ? new Date(tenant.created_at).toLocaleDateString('en-PH', { year:'numeric', month:'long', day:'numeric' }) : '—'}</dd>
                                </dl>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>`;

        document.getElementById('dash-logout-btn')?.addEventListener('click', async () => {
            await apiLogout();
            state.user = null; state.tenant = null; state.csrfToken = null;
            navigate('login');
            showToast('You have been logged out.', 'success');
        });
    }

    // ─── API layer ──────────────────────────────────────────────────────────

    const API_BASE = 'php/api.php';

    /**
     * Core API call. All requests go through here — never raw fetch().
     *
     * @param {string} action   The ?action= value
     * @param {object} payload  Body (POST) or query params (GET)
     * @param {string} method   'POST' or 'GET'
     * @returns {Promise<object|null>}
     */
    async function apiCall(action, payload = {}, method = 'POST') {
        try {
            let url = `${API_BASE}?action=${encodeURIComponent(action)}`;
            const opts = {
                method,
                credentials: 'same-origin',
                headers: {},
            };

            if (method === 'POST') {
                opts.headers['Content-Type'] = 'application/json';
                // Attach CSRF token on protected POST actions
                if (state.csrfToken) {
                    opts.headers['X-CSRF-Token'] = state.csrfToken;
                    payload.csrf_token = state.csrfToken;
                }
                opts.body = JSON.stringify(payload);
            } else if (method === 'GET' && payload) {
                const qs = new URLSearchParams(payload).toString();
                if (qs) url += '&' + qs;
            }

            const resp = await fetch(url, opts);
            const data = await resp.json();

            // Handle 429 (rate limited) globally
            if (resp.status === 429) {
                showToast(data?.message || 'Too many requests. Please wait a moment.', 'warning');
                return data;
            }

            return data;
        } catch (err) {
            console.error('API error:', action, err);
            return { status: 'error', message: 'Network error. Please check your connection.' };
        }
    }

    async function apiRegister(data)   { return apiCall('register', data, 'POST'); }
    async function apiLogin(data)      { return apiCall('login', data, 'POST'); }
    async function apiResend(email)    { return apiCall('resend_verification', { email }, 'POST'); }
    async function apiLogout()         { return apiCall('logout', {}, 'POST'); }

    async function apiVerify(token) {
        return apiCall('verify_email', { token }, 'GET');
    }

    async function apiGetDashboard() {
        return apiCall('get_dashboard', {}, 'GET');
    }

    // ─── Public API ──────────────────────────────────────────────────────────
    return { init, navigate, sanitizeHTML, showToast, state };
})();

document.addEventListener('DOMContentLoaded', () => SaasApp.init());
