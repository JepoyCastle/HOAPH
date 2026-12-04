/**
 * saas_app.js — HOA PH SaaS Frontend
 *
 * Routes: #register | #login | #dashboard | #billing | #verify | #resend | (default = marketing)
 */
/* global SaasWizard */

const SaasApp = (() => {
    'use strict';

    // ─── State ───────────────────────────────────────────────────────────────
    const state = {
        user:         null,
        tenant:       null,
        csrfToken:    null,
        page:         null,
        subscription: null,
        invoices:     null,
        payments:     null,
        paymentMethods: null,
        billingOptions: null,
        dashboardData: null,
    };

    // ─── Utilities ───────────────────────────────────────────────────────────

    /**
     * Get an element by ID cast to HTMLInputElement.
     * @param {string} id
     * @returns {HTMLInputElement}
     */
    function inputEl(id) {
        return /** @type {HTMLInputElement} */ (document.getElementById(id));
    }

    function sanitizeHTML(str) {
        if (str == null) return '';
        return String(str)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#x27;');
    }

    function formatCurrency(amount) {
        const num = Number.parseFloat(amount || 0);
        return '₱' + num.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function formatDate(dateStr) {
        if (!dateStr) return '—';
        return new Date(dateStr).toLocaleDateString('en-PH', {
            year: 'numeric', month: 'short', day: 'numeric'
        });
    }

    function showToast(message, type = 'success') {
        let container = document.getElementById('saas-toast-container');
        if (!container) {
            container = document.createElement('div');
            container.id = 'saas-toast-container';
            container.style.cssText = 'position:fixed;top:1.2rem;right:1.2rem;z-index:9999;min-width:280px';
            document.body.appendChild(container);
        }
        let bg = 'bg-danger';
        if (type === 'success') bg = 'bg-success';
        else if (type === 'warning') bg = 'bg-warning text-dark';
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

    function escHtml(str) {
        const d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    }

    function showFieldError(inputId, message) {
        const input = document.getElementById(inputId);
        if (!input) return;
        input.classList.add('is-invalid');
        if (input.type === 'checkbox') {
            // A checkbox sits before its label: the message goes after the label, inside .form-check
            // (clearErrors removes it again).
            const holder = input.closest('.form-check') || input.parentElement;
            let cfb = holder.querySelector(':scope > .invalid-feedback');
            if (!cfb) {
                cfb = document.createElement('div');
                cfb.className = 'invalid-feedback d-block';
                cfb.setAttribute('role', 'alert');
                holder.appendChild(cfb);
            }
            cfb.textContent = message;
            return;
        }
        let fb = input.nextElementSibling;
        if (!fb?.classList.contains('invalid-feedback')) {
            fb = document.createElement('div');
            fb.className = 'invalid-feedback';
            input.after(fb);
        }
        fb.textContent = message;
    }

    function clearErrors(form) {
        if (!form) return;
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        form.querySelectorAll('.invalid-feedback').forEach(el => el.remove());
        const alert = form.querySelector('.form-alert');
        if (alert) alert.remove();
    }

    function showFormAlert(form, message, type = 'danger') {
        clearErrors(form);
        const div = document.createElement('div');
        div.className = `alert alert-${type} form-alert mt-3`;
        div.textContent = message;
        form.prepend(div);
    }

    // ─── Router ──────────────────────────────────────────────────────────────

    const SPA_ROUTES = new Set(['register', 'login', 'dashboard', 'billing', 'account', 'verify', 'resend', 'forgot-password', 'reset-password', 'confirm-email', 'wizard']);
    const appEl = () => document.getElementById('saas-app');
    const marketingEl = () => document.getElementById('marketing-content');

    function navigate(hash) {
        globalThis.location.hash = hash;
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
        stopProvisionPolling();   // a poll belongs to one dashboard render; never leave one running
        const raw   = globalThis.location.hash.replace('#', '').split('?')[0];
        const query = Object.fromEntries(new URLSearchParams(globalThis.location.hash.split('?')[1] || ''));
        const page  = raw || 'home';
        state.page  = page;

        if (!SPA_ROUTES.has(page)) {
            // If user is logged in and visits root/marketing page, redirect to dashboard
            if (state.user || state.csrfToken) {
                navigate('dashboard');
                return;
            }
            // Check for active server session (page refresh clears JS state but cookie persists)
            if (page === 'home') {
                apiGetDashboard().then(res => {
                    if (res?.status === 'success') {
                        state.user      = res.data.user;
                        state.tenant    = res.data.tenant;
                        state.csrfToken = res.data.csrf_token;
                        navigate('dashboard');
                    }
                }).catch(() => {});
            }
            showMarketingView();
            return;
        }

        showSpaView();
        const container = appEl();
        if (!container) return;
        container.innerHTML = '';

        switch (page) {
            case 'register':         renderRegisterPage(container); break;
            case 'login':            renderLoginPage(container);    break;
            case 'forgot-password':  renderForgotPasswordPage(container); break;
            case 'reset-password':   renderResetPasswordPage(container, query.token || ''); break;
            case 'confirm-email':    renderConfirmEmailPage(container, query.token || ''); break;
            case 'dashboard':        renderDashboardPage(container); break;
            case 'billing':          renderBillingPage(container, query); break;
            case 'account':          renderAccountPage(container); break;
            case 'verify':           renderVerifyPage(container, query.token || ''); break;
            case 'resend':           renderResendPage(container);   break;
            case 'wizard':           renderWizardPage(container);   break;
        }
    }

    function init() {
        SaasCookies.init();
        globalThis.addEventListener('hashchange', route);
        route();
    }

    // --- Cookie consent ------------------------------------------------------
    const SaasCookies = (() => {
        const KEY = 'hoaph_cookie_consent_v1';

        function has() {
            try { return localStorage.getItem(KEY) === 'accepted'; } catch (_) { return false; }
        }

        function set(value) {
            try { localStorage.setItem(KEY, value); } catch (_) {}
        }

        function dismiss() {
            document.getElementById('saas-cookie-banner')?.remove();
        }

        function render(opts = {}) {
            if (document.getElementById('saas-cookie-banner')) return;
            const onAccept = opts.onAccept || (() => {});
            const banner = document.createElement('div');
            banner.id = 'saas-cookie-banner';
            banner.innerHTML = `
                <div class="saas-cookie-card shadow-lg" role="dialog" aria-label="Cookie consent">
                    <div class="d-flex align-items-start gap-3 flex-wrap">
                        <div class="saas-cookie-icon"><i class="bi bi-cookie"></i></div>
                        <div class="flex-grow-1" style="min-width:240px;">
                            <div class="fw-semibold mb-1">We use cookies</div>
                            <div class="small text-muted">
                                HOA PH uses essential cookies for sign-in and (if you opt in) a
                                long-lived <em>Remember me</em> cookie so you don't have to log in
                                every visit. We do <strong>not</strong> use advertising cookies.
                                See our <a href="/cookies.html" target="_blank" rel="noopener">Cookie Policy</a>.
                            </div>
                        </div>
                        <div class="d-flex gap-2 align-items-center ms-auto">
                            <button type="button" class="btn btn-sm btn-outline-secondary" id="saas-cookie-decline">
                                Essential only
                            </button>
                            <button type="button" class="btn btn-sm btn-success fw-semibold" id="saas-cookie-accept">
                                <i class="bi bi-check2 me-1"></i>Accept all
                            </button>
                        </div>
                    </div>
                </div>`;
            document.body.appendChild(banner);
            banner.querySelector('#saas-cookie-accept').addEventListener('click', () => {
                set('accepted');
                dismiss();
                onAccept();
            });
            banner.querySelector('#saas-cookie-decline').addEventListener('click', () => {
                set('declined');
                dismiss();
            });
        }

        function init() {
            try {
                if (localStorage.getItem(KEY)) return; // already chose
            } catch (_) { return; }
            render();
        }

        function requestConsent(onAccept) { render({ onAccept }); }

        return { init, has, requestConsent, dismiss };
    })();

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

    // ─── Dashboard Nav (shared by dashboard + billing) ───────────────────────

    function renderDashboardNav(safeName, activeTab = 'dashboard') {
        const tabs = [
            { id: 'dashboard', icon: 'bi-speedometer2', label: 'Dashboard' },
            { id: 'billing',   icon: 'bi-credit-card',  label: 'Billing' },
            { id: 'account',   icon: 'bi-gear',         label: 'Account' },
        ];
        const tabsHTML = tabs.map(t => `
            <li class="nav-item">
                <a class="nav-link ${t.id === activeTab ? 'active' : ''}" href="#${t.id}">
                    <i class="bi ${t.icon} me-1"></i>${t.label}
                </a>
            </li>`).join('');

        return `
        <nav class="navbar navbar-expand-lg saas-dash-nav border-bottom">
            <div class="container">
                <a class="navbar-brand fw-bold text-dark" href="#">
                    <i class="bi bi-buildings me-1 text-primary"></i> HOA PH
                </a>
                <ul class="navbar-nav me-auto ms-4 d-none d-md-flex">
                    ${tabsHTML}
                </ul>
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
        <!-- Mobile tabs -->
        <div class="d-md-none border-bottom bg-white">
            <div class="container">
                <ul class="nav nav-pills nav-fill py-2">
                    ${tabsHTML}
                </ul>
            </div>
        </div>`;
    }

    // Adopt a successful sign-in (login, or the sign-in that follows a verified email link).
    // Everything cached for a previous account in this browser is cleared first, so one
    // account's data is never drawn for the next one that signs in.
    function applyAuthResult(result) {
        state.subscription = null; state.invoices = null; state.payments = null;
        state.paymentMethods = null; state.billingOptions = null; state.dashboardData = null;
        state.user      = result.user;
        state.csrfToken = result.csrf_token;
        // Build tenant from the response so the dashboard renders correctly immediately
        state.tenant = {
            hoa_name:     result.user.hoa_name || '',
            status:       result.user.tenant_status || 'active',
            instance_url: result.user.instance_url || '',
            plan:         result.user.plan || 'trial',
            admin_login:  result.user.email,
        };
    }

    function bindLogout() {
        document.getElementById('dash-logout-btn')?.addEventListener('click', async () => {
            await apiLogout();
            stopProvisionPolling();
            state.user = null; state.tenant = null; state.csrfToken = null;
            state.subscription = null; state.invoices = null; state.payments = null;
            state.paymentMethods = null; state.billingOptions = null; state.dashboardData = null;
            navigate('login');
            showToast('You have been logged out.', 'success');
        });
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
        if (!data.accept_terms)
            errors.accept_terms = 'Please agree to the Terms of Service to continue.';
        if (!data.accept_privacy)
            errors.accept_privacy = 'Please confirm you have read the Data Privacy Notice.';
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
                <div class="mb-3">
                    <label for="reg-confirm" class="form-label fw-semibold">
                        <i class="bi bi-lock-fill me-1 text-primary"></i>Confirm Password
                    </label>
                    <input type="password" id="reg-confirm" class="form-control form-control-lg"
                           placeholder="Repeat your password" maxlength="128" autocomplete="new-password">
                </div>
                <div class="form-check mb-2">
                    <input type="checkbox" class="form-check-input" id="reg-accept-terms">
                    <label for="reg-accept-terms" class="form-check-label">
                        I agree to the <a href="/terms.html" target="_blank" rel="noopener">Terms of Service</a>.
                    </label>
                </div>
                <div class="form-check mb-4">
                    <input type="checkbox" class="form-check-input" id="reg-accept-privacy">
                    <label for="reg-accept-privacy" class="form-check-label">
                        I have read the <a href="/privacy.html" target="_blank" rel="noopener">Data Privacy Notice</a>
                        and agree to the processing of my personal data under the Data Privacy Act of 2012 (RA 10173).
                    </label>
                </div>
                <button type="submit" id="reg-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                    Create My HOA Account <i class="bi bi-arrow-right ms-1"></i>
                </button>
            </form>`;
        const footer = `Already have an account? <a href="#login" class="text-primary fw-semibold">Log in</a>`;
        renderAuthCard(container, 'Get Started', body, footer);
        bindRegisterForm(document.getElementById('register-form'));
    }

    function bindRegisterForm(form) {
        document.getElementById('toggle-reg-pass')?.addEventListener('click', () => {
            const inp = inputEl('reg-password');
            const icon = document.querySelector('#toggle-reg-pass i');
            inp.type = inp.type === 'password' ? 'text' : 'password';
            icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
        });
        document.getElementById('reg-password')?.addEventListener('input', function () {
            const val = /** @type {HTMLInputElement} */ (this).value;
            const bar = document.getElementById('reg-pw-bar');
            const lbl = document.getElementById('reg-pw-label');
            const wrap = document.getElementById('reg-pw-strength');
            if (!val) { wrap.style.display = 'none'; return; }
            wrap.style.display = 'block';
            let score = 0;
            if (val.length >= 8) score++;
            if (/[A-Z]/.test(val)) score++;
            if (/\d/.test(val)) score++;
            if (/[^A-Za-z0-9]/.test(val)) score++;
            const levels = [
                { pct: 25, cls: 'bg-danger', text: 'Weak' },
                { pct: 50, cls: 'bg-warning', text: 'Fair' },
                { pct: 75, cls: 'bg-info', text: 'Good' },
                { pct: 100, cls: 'bg-success', text: 'Strong' },
            ];
            const lvl = levels[score - 1] || levels[0];
            bar.style.width = lvl.pct + '%';
            bar.className = 'progress-bar ' + lvl.cls;
            lbl.textContent = lvl.text;
        });
        document.getElementById('reg-confirm')?.addEventListener('input', /** @this {HTMLInputElement} */ function () {
            const pw = inputEl('reg-password')?.value || '';
            if (this.value && this.value !== pw) {
                this.classList.add('is-invalid');
            } else {
                this.classList.remove('is-invalid');
            }
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearErrors(form);
            const data = {
                hoa_name:         inputEl('reg-hoa-name')?.value.trim() || '',
                full_name:        inputEl('reg-full-name')?.value.trim() || '',
                email:            inputEl('reg-email')?.value.trim().toLowerCase() || '',
                password:         inputEl('reg-password')?.value || '',
                confirm_password: inputEl('reg-confirm')?.value || '',
                accept_terms:     !!inputEl('reg-accept-terms')?.checked,
                accept_privacy:   !!inputEl('reg-accept-privacy')?.checked,
            };
            const { valid, errors } = validateRegisterForm(data);
            if (!valid) {
                if (errors.hoa_name)        showFieldError('reg-hoa-name', errors.hoa_name);
                if (errors.full_name)       showFieldError('reg-full-name', errors.full_name);
                if (errors.email)           showFieldError('reg-email', errors.email);
                if (errors.password)        showFieldError('reg-password', errors.password);
                if (errors.confirm_password) showFieldError('reg-confirm', errors.confirm_password);
                if (errors.accept_terms)    showFieldError('reg-accept-terms', errors.accept_terms);
                if (errors.accept_privacy)  showFieldError('reg-accept-privacy', errors.accept_privacy);
                return;
            }
            const btn = document.getElementById('reg-submit');
            setLoading(btn, true);
            const result = await apiRegister({
                hoa_name: data.hoa_name, full_name: data.full_name,
                email: data.email, password: data.password,
                accept_terms: data.accept_terms, accept_privacy: data.accept_privacy,
            });
            setLoading(btn, false);
            const fieldInputs = { email: 'reg-email', accept_terms: 'reg-accept-terms', accept_privacy: 'reg-accept-privacy' };
            if (result?.status === 'success') {
                renderRegisterSuccess(appEl(), sanitizeHTML(data.email), result, data.email);
            } else if (result?.field && fieldInputs[result.field]) {
                showFieldError(fieldInputs[result.field], result.message);
            } else {
                showFormAlert(form, result?.message || 'Registration failed. Please try again.');
            }
        });
    }

    // `result` is the register API response. Older responses carry no mail_sent
    // flag; treat those as "sent" so a stale cache never shows a false alarm.
    function renderRegisterSuccess(container, safeEmail, result, rawEmail) {
        const mailSent = result?.mail_sent !== false;
        const sender   = sanitizeHTML(result?.sender || '');
        const hours    = Number(result?.expires_in_hours) || 24;
        const status   = mailSent
            ? `<p class="text-muted mb-3">
                 We've sent an email${sender ? ` from <strong>${sender}</strong>` : ''}
                 to <strong>${safeEmail}</strong>. Open it to finish setting up your account;
                 the link expires in ${hours} hours. If this address already has an HOA PH account,
                 the email will say so and show you how to log in.
               </p>`
            : `<div class="alert alert-warning mb-3">
                 <i class="bi bi-exclamation-triangle me-1"></i>
                 ${sanitizeHTML(result?.message || 'We could not send the verification email.')}
               </div>`;
        renderAuthCard(container,
            '<i class="bi bi-envelope-check text-success me-2"></i>Check Your Email',
            `${status}
             <div class="alert alert-info mb-3">
                 <i class="bi bi-info-circle me-1"></i>
                 Didn't receive it? Check your spam folder or Promotions tab, then request a new link below.
             </div>
             <button type="button" class="btn btn-outline-primary w-100 mb-2" id="reg-resend-btn" disabled>Send a new link</button>
             <div id="reg-resend-status" class="small text-muted mb-3" role="status" aria-live="polite"></div>
             <a href="#login" class="btn btn-outline-secondary w-100">Back to Login</a>`,
        );
        bindResendButton(rawEmail || '', RESEND_COOLDOWN_SECONDS);
    }

    // The cooldown after the card appears, and after each resend, in seconds. The server
    // enforces its own limit; this only keeps people from clicking into it.
    const RESEND_COOLDOWN_SECONDS = 60;

    // "Send a new link" button with a visible countdown (kept in sessionStorage so a
    // re-render does not reset it) and an inline, screen-reader-announced result.
    function bindResendButton(rawEmail, initialWaitSeconds) {
        const btn    = document.getElementById('reg-resend-btn');
        const status = document.getElementById('reg-resend-status');
        if (!btn || !status) return;
        const KEY = 'hoaph_resend_until';
        let until = 0;
        try { until = Number(sessionStorage.getItem(KEY)) || 0; } catch { until = 0; }
        const setUntil = (ms) => {
            until = ms;
            try { sessionStorage.setItem(KEY, String(ms)); } catch { /* private mode: the countdown just is not remembered */ }
        };
        if (initialWaitSeconds > 0 && until < Date.now()) setUntil(Date.now() + initialWaitSeconds * 1000);

        const tick = () => {
            if (!document.body.contains(btn)) return;         // the card was replaced
            const left = Math.ceil((until - Date.now()) / 1000);
            if (left > 0) {
                btn.disabled = true;
                btn.textContent = 'Send a new link (' + left + ' s)';
                setTimeout(tick, 1000);
            } else {
                btn.disabled = false;
                btn.textContent = 'Send a new link';
            }
        };

        btn.addEventListener('click', async () => {
            btn.disabled = true;
            status.textContent = 'Sending…';
            const res = await apiCall('resend_verification', { email: rawEmail }, 'POST', { silent429: true });
            if (res?.status === 'success') {
                status.textContent = 'A new link has been sent to ' + rawEmail + ' if it is waiting for verification. '
                    + 'It can take a few minutes to arrive; check your spam folder too.';
                setUntil(Date.now() + (Number(res.retry_after) || RESEND_COOLDOWN_SECONDS) * 1000);
            } else if (res?.code === 'rate_limited') {
                status.textContent = res.message || 'Please wait a moment before requesting another link.';
                setUntil(Date.now() + (Number(res.retry_after) || RESEND_COOLDOWN_SECONDS) * 1000);
            } else {
                status.textContent = res?.message || 'We could not send the link. Please try again.';
                setUntil(Date.now());
            }
            tick();
        });
        tick();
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
            <p class="text-muted mb-4">Sign in to your HOA PH account.</p>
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
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="login-remember">
                        <label class="form-check-label small" for="login-remember">
                            Keep me signed in for 30 days
                        </label>
                    </div>
                    <a href="#forgot-password" class="text-muted small">Forgot your password?</a>
                </div>
                <p id="login-remember-hint" class="text-muted small mb-3 d-none">
                    <i class="bi bi-info-circle me-1"></i>
                    Uses a secure cookie on this device. We&rsquo;ll ask you to accept cookies first.
                </p>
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
            const inp  = inputEl('login-password');
            const icon = document.querySelector('#toggle-login-pass i');
            inp.type   = inp.type === 'password' ? 'text' : 'password';
            icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
        });
        const remember = document.getElementById('login-remember');
        const hint     = document.getElementById('login-remember-hint');
        remember?.addEventListener('change', () => {
            const consent = SaasCookies.has();
            if (remember.checked && !consent) {
                hint?.classList.remove('d-none');
                SaasCookies.requestConsent(() => {
                    hint?.classList.add('d-none');
                });
            } else {
                hint?.classList.add('d-none');
            }
        });
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearErrors(form);
            document.getElementById('login-not-verified')?.classList.add('d-none');
            const wantRemember = !!remember?.checked;
            const data = {
                email:    inputEl('login-email')?.value.trim().toLowerCase() || '',
                password: inputEl('login-password')?.value || '',
                remember: wantRemember ? 1 : 0,
                cookie_consent: SaasCookies.has() ? 1 : 0,
            };
            const { valid, errors } = validateLoginForm(data);
            if (!valid) {
                if (errors.email)    showFieldError('login-email', errors.email);
                if (errors.password) showFieldError('login-password', errors.password);
                return;
            }
            const btn = document.getElementById('login-submit');
            setLoading(btn, true);
            const result = await apiLogin(data);
            setLoading(btn, false);
            if (result?.status === 'success') {
                applyAuthResult(result);
                navigate('dashboard');
            } else if (result?.code === 'email_not_verified') {
                document.getElementById('login-not-verified')?.classList.remove('d-none');
            } else {
                showFormAlert(form, result?.message || 'Invalid email or password.');
            }
        });
    }

    // ─── Forgot / Reset Password ─────────────────────────────────────────────

    function renderForgotPasswordPage(container) {
        const body = `
            <p class="text-muted mb-4">Enter your email address and we'll send you a link to reset your password.</p>
            <form id="forgot-form" novalidate>
                <div class="mb-4">
                    <label for="forgot-email" class="form-label fw-semibold">
                        <i class="bi bi-envelope me-1 text-primary"></i>Email Address
                    </label>
                    <input type="email" id="forgot-email" class="form-control form-control-lg"
                           placeholder="you@example.com" autocomplete="email">
                </div>
                <button type="submit" id="forgot-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                    Send Reset Link <i class="bi bi-send ms-1"></i>
                </button>
            </form>`;
        const footer = `Remember your password? <a href="#login" class="text-primary fw-semibold">Log in</a>`;
        renderAuthCard(container, 'Forgot Password', body, footer);

        document.getElementById('forgot-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = /** @type {HTMLElement} */ (e.target);
            clearErrors(form);
            const email = inputEl('forgot-email')?.value.trim().toLowerCase() || '';
            if (!email || !/\S+@\S+\.\S+/.test(email)) {
                showFieldError('forgot-email', 'Please enter a valid email address.');
                return;
            }
            const btn = document.getElementById('forgot-submit');
            setLoading(btn, true);
            const res = await apiForgotPassword(email);
            setLoading(btn, false);
            if (res?.status === 'success') {
                form.innerHTML = `
                    <div class="text-center py-3">
                        <i class="bi bi-check-circle-fill text-success" style="font-size:3rem"></i>
                        <h5 class="mt-3">Check Your Email</h5>
                        <p class="text-muted">${escHtml(res.message)}</p>
                        <a href="#login" class="btn btn-outline-primary mt-2">Back to Login</a>
                    </div>`;
            } else {
                showFormAlert(form, res?.message || 'Something went wrong. Please try again.');
            }
        });
    }

    function renderResetPasswordPage(container, token) {
        if (!token) {
            renderAuthCard(container, 'Invalid Link', `
                <div class="text-center py-3">
                    <i class="bi bi-x-circle-fill text-danger" style="font-size:3rem"></i>
                    <p class="text-muted mt-3">This reset link is invalid or missing a token.</p>
                    <a href="#forgot-password" class="btn btn-primary mt-2">Request a new link</a>
                </div>`, '');
            return;
        }

        // Show loading while we validate the token
        renderAuthCard(container, 'Reset Password', `
            <div class="text-center py-4">
                <div class="spinner-border text-primary" role="status"></div>
                <p class="text-muted mt-3">Validating your reset link…</p>
            </div>`, '');

        apiValidateResetToken(token).then(res => {
            if (res?.status !== 'success') {
                const showRetry = res?.code === 'token_expired';
                renderAuthCard(container, 'Reset Password', `
                    <div class="text-center py-3">
                        <i class="bi bi-x-circle-fill text-danger" style="font-size:3rem"></i>
                        <p class="text-muted mt-3">${escHtml(res?.message || 'Invalid link.')}</p>
                        ${showRetry ? '<a href="#forgot-password" class="btn btn-primary mt-2">Request a new link</a>' : '<a href="#login" class="btn btn-outline-primary mt-2">Back to Login</a>'}
                    </div>`, '');
                return;
            }

            // Token is valid — show the reset form
            const body = `
                <p class="text-muted mb-4">Choose a new password for your account.</p>
                <form id="reset-form" novalidate>
                    <div class="mb-3">
                        <label for="reset-password" class="form-label fw-semibold">
                            <i class="bi bi-lock me-1 text-primary"></i>New Password
                        </label>
                        <div class="input-group">
                            <input type="password" id="reset-password" class="form-control form-control-lg"
                                   placeholder="At least 8 characters" autocomplete="new-password">
                            <button type="button" class="btn btn-outline-secondary" id="toggle-reset-pass">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label for="reset-confirm" class="form-label fw-semibold">
                            <i class="bi bi-lock-fill me-1 text-primary"></i>Confirm Password
                        </label>
                        <input type="password" id="reset-confirm" class="form-control form-control-lg"
                               placeholder="Re-enter password" autocomplete="new-password">
                    </div>
                    <button type="submit" id="reset-submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                        Reset Password <i class="bi bi-check-lg ms-1"></i>
                    </button>
                </form>`;
            const footer = `Remember your password? <a href="#login" class="text-primary fw-semibold">Log in</a>`;
            renderAuthCard(container, 'Reset Password', body, footer);

            document.getElementById('toggle-reset-pass')?.addEventListener('click', () => {
                const inp  = inputEl('reset-password');
                const icon = document.querySelector('#toggle-reset-pass i');
                inp.type   = inp.type === 'password' ? 'text' : 'password';
                icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
            });

            document.getElementById('reset-form').addEventListener('submit', async (ev) => {
                ev.preventDefault();
                const form = /** @type {HTMLElement} */ (ev.target);
                clearErrors(form);
                const password         = inputEl('reset-password')?.value || '';
                const confirm_password = inputEl('reset-confirm')?.value || '';
                if (password.length < 8) {
                    showFieldError('reset-password', 'Password must be at least 8 characters.');
                    return;
                }
                // eslint-disable-next-line security/detect-possible-timing-attacks
                if (password !== confirm_password) {
                    showFieldError('reset-confirm', 'Passwords do not match.');
                    return;
                }
                const btn = document.getElementById('reset-submit');
                setLoading(btn, true);
                const result = await apiResetPassword(token, password, confirm_password);
                setLoading(btn, false);
                if (result?.status === 'success') {
                    form.innerHTML = `
                        <div class="text-center py-3">
                            <i class="bi bi-check-circle-fill text-success" style="font-size:3rem"></i>
                            <h5 class="mt-3">Password Reset!</h5>
                            <p class="text-muted">${escHtml(result.message)}</p>
                            <a href="#login" class="btn btn-primary mt-2">Log In</a>
                        </div>`;
                } else {
                    showFormAlert(form, result?.message || 'Reset failed. Please try again.');
                }
            });
        });
    }

    // ─── Password reset API calls ─────────────────────────────────────────────

    async function apiForgotPassword(email) {
        return apiCall('forgot_password', { email });
    }

    async function apiValidateResetToken(token) {
        return apiCall('validate_reset_token', { token });
    }

    async function apiResetPassword(token, password, confirm_password) {
        return apiCall('reset_password', { token, password, confirm_password });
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
        renderAuthCard(container,
            '<i class="bi bi-envelope-check text-primary me-2"></i>Verifying Your Email…',
            `<div class="text-center py-3">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="text-muted mt-3 mb-0">Verifying your email address, please wait.</p>
             </div>`,
        );
        apiVerify(token).then(result => {
            if (result?.status === 'success' && result?.session && result?.user) {
                // Signed in by the verification itself (the browser that registered the account).
                // location.replace swaps the token URL out of history so Back cannot replay it.
                applyAuthResult(result);
                renderAuthCard(container,
                    '<i class="bi bi-check-circle-fill text-success me-2"></i>Email Verified!',
                    `<p class="text-muted mb-0">Taking you to your dashboard…</p>`
                );
                location.replace('#dashboard');
                return;
            }
            if (result?.code === 'already_verified') {
                renderAuthCard(container,
                    '<i class="bi bi-check-circle-fill text-success me-2"></i>Already Verified',
                    `<p class="text-muted mb-4">This link has already been used, and your email is verified.</p>
                     <a href="#login" class="btn btn-primary btn-lg w-100 fw-semibold">
                         Already verified? Log in <i class="bi bi-arrow-right ms-1"></i>
                     </a>`
                );
                return;
            }
            if (result?.code === 'link_replaced') {
                renderAuthCard(container,
                    '<i class="bi bi-envelope-arrow-up text-warning me-2"></i>A Newer Link Was Sent',
                    `<p class="text-muted mb-3">${sanitizeHTML(result.message || 'Use the latest email we sent you, or request a new link.')}</p>
                     <a href="#resend" class="btn btn-primary btn-lg w-100">Request a New Link</a>`
                );
                return;
            }
            if (result?.status === 'success' && result?.code === 'active') {
                renderAuthCard(container,
                    '<i class="bi bi-check-circle-fill text-success me-2"></i>Email Verified!',
                    `<p class="text-muted mb-4">Your email has been verified and your HOA instance is ready. Log in with the email address and password you registered with.</p>
                     <a href="#login" class="btn btn-primary btn-lg w-100 fw-semibold">
                         Log In Now <i class="bi bi-arrow-right ms-1"></i>
                     </a>`
                );
            } else if (result?.code === 'provisioning') {
                renderAuthCard(container,
                    '<i class="bi bi-gear-wide-connected text-primary me-2"></i>Setting Up Your HOA…',
                    `<p class="text-muted mb-4">Email verified! We're setting up your HOA system now. This usually takes a minute or two.
                        Log in with the email address and password you registered with to follow the progress.</p>
                     <a href="#login" class="btn btn-primary btn-lg w-100 fw-semibold">
                         Log In <i class="bi bi-arrow-right ms-1"></i>
                     </a>`
                );
            } else if (result?.code === 'token_expired') {
                renderAuthCard(container,
                    '<i class="bi bi-clock-history text-warning me-2"></i>Link Expired',
                    `<p class="text-muted mb-3">This verification link has expired.</p>
                     <a href="#resend" class="btn btn-primary btn-lg w-100">Get a New Link</a>`
                );
            } else if (result?.status === 'success') {
                // Verified, but the account is not active right now (e.g. suspended).
                renderAuthCard(container,
                    '<i class="bi bi-check-circle-fill text-success me-2"></i>Email Verified',
                    `<p class="text-muted mb-4">${sanitizeHTML(result.message || 'Your email has been verified.')}</p>
                     <a href="#login" class="btn btn-primary btn-lg w-100 fw-semibold">Log In</a>`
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
            const form  = /** @type {HTMLElement} */ (e.currentTarget);
            clearErrors(form);
            const email = inputEl('resend-email')?.value.trim().toLowerCase() || '';
            const emailRe = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            if (!emailRe.test(email)) {
                showFieldError('resend-email', 'Please enter a valid email address.');
                return;
            }
            const btn = document.getElementById('resend-submit');
            setLoading(btn, true);
            const res = await apiResend(email);
            setLoading(btn, false);
            if (res?.code === 'rate_limited') {
                showFormAlert(form, res.message || 'Please wait a moment before requesting another link.', 'warning');
                return;
            }
            if (res?.status !== 'success') {
                showFormAlert(form, res?.message || 'We could not send the link. Please try again.');
                return;
            }
            form.innerHTML = `
                <div class="alert alert-success">
                    <i class="bi bi-check-circle me-1"></i>
                    If an unverified account exists for that email, a new link has been sent.
                    Check your inbox (and spam folder). The link expires in 24 hours.
                </div>
                <a href="#login" class="btn btn-outline-primary w-100 mt-2">Back to Login</a>`;
        });
    }

    // ─── Dashboard page ───────────────────────────────────────────────────────

    const STATUS_CONFIG = {
        pending_verification: {
            icon: 'bi-envelope-exclamation', color: 'warning',
            label: 'Awaiting Email Verification',
            message: 'Check your inbox and click the verification link to activate your account.',
            action: `<a href="#resend" class="btn btn-warning">Resend Verification Email</a>`,
        },
        pending_provisioning: {
            icon: 'bi-gear-wide-connected', color: 'info',
            label: 'Setting Up Your HOA System…',
            message: 'Your HOA instance is being set up. This usually takes a minute or two, and this page updates by itself.',
            action: null,
        },
        active: {
            icon: 'bi-check-circle-fill', color: 'success',
            label: 'Active', message: 'Your HOA management system is live and ready to use.',
            action: null,
        },
        suspended: {
            icon: 'bi-slash-circle', color: 'danger',
            label: 'Account Suspended', message: 'Your account has been suspended. Please contact support.',
            action: null,
        },
        cancelled: {
            icon: 'bi-x-circle', color: 'secondary',
            label: 'Cancelled', message: 'This account has been cancelled.',
            action: null,
        },
    };

    // ─── New-HOA provisioning progress (HOAPH-23) ─────────────────────────────
    // Setting up a new HOA runs in a background worker. The dashboard shows where it is
    // and polls a light endpoint (get_provision_status) until the HOA is ready.
    let provisionPollTimer = null;

    const PROVISION_STAGES = {
        queued:      { pct: 5,  text: 'Waiting for a free slot…' },
        starting:    { pct: 10, text: 'Getting started…' },
        database:    { pct: 25, text: 'Creating your HOA database…' },
        schema:      { pct: 50, text: 'Loading your HOA system…' },
        config:      { pct: 70, text: 'Connecting everything together…' },
        certificate: { pct: 85, text: 'Securing your HOA address…' },
        finishing:   { pct: 95, text: 'Almost done…' },
        failed:      { pct: 50, text: 'That step took longer than expected. Trying again…' },
    };

    function provisionStatusHTML(p) {
        const st    = p?.state || 'working';
        const stage = PROVISION_STAGES[p?.stage] || PROVISION_STAGES.queued;
        if (st === 'failed') {
            return `<div class="alert alert-warning text-start mb-0">
                This is taking longer than usual. We have been notified and are looking into it.
                You can close this page and log in again later.
            </div>`;
        }
        const text = st === 'retrying'
            ? 'That step took longer than expected. We are trying again automatically.'
            : stage.text;
        return `<div class="progress mb-2" style="height:8px" aria-hidden="true">
                    <div class="progress-bar progress-bar-striped progress-bar-animated bg-success" style="width:${stage.pct}%"></div>
                </div>
                <p class="small text-muted mb-0">${sanitizeHTML(text)}</p>`;
    }

    function stopProvisionPolling() {
        if (provisionPollTimer) {
            clearTimeout(provisionPollTimer);
            provisionPollTimer = null;
        }
    }

    // Exactly one loop at a time: it is stopped on every navigation (route()) and before
    // a new one starts. Every 3 s for the first 3 minutes, then every 10 s. It pauses
    // while the tab is hidden, ignores network errors and 5xx pages (it just tries
    // again) and leaves only when the session is gone (401) or the HOA is ready.
    function startProvisionPolling(container) {
        stopProvisionPolling();
        const startedAt = Date.now();
        const schedule = () => {
            provisionPollTimer = setTimeout(tick, (Date.now() - startedAt) < 180000 ? 3000 : 10000);
        };
        async function tick() {
            provisionPollTimer = null;
            if (state.page !== 'dashboard') return;
            if (document.hidden) { schedule(); return; }
            const res = await apiGetProvisionStatus();
            if (state.page !== 'dashboard') return;
            if (res?.httpStatus === 401) { navigate('login'); return; }
            if (res?.status === 'success') {
                const p = res.data?.provisioning || {};
                if (p.state === 'ready') {
                    state.dashboardData = null;       // refetch once, then draw the active dashboard
                    renderDashboardPage(container);
                    return;
                }
                const el = document.getElementById('provision-status');
                if (el) el.innerHTML = provisionStatusHTML(p);
            }
            schedule();
        }
        schedule();
    }

    async function ensureDashboardData() {
        // Always fetch fresh data from server to get accurate tenant status
        const result = await apiGetDashboard();
        if (result?.status === 'success') {
            state.user      = result.data.user;
            state.tenant    = result.data.tenant;
            state.csrfToken = result.data.csrf_token;
            state.dashboardData = result.data;
            return true;
        }
        return false;
    }

    // ─── Wizard Page ───────────────────────────────────────────────────────

    async function renderWizardPage(container) {
        if (!state.user) {
            container.innerHTML = `
            <div class="saas-auth-bg">
                <div class="container py-5 text-center">
                    <div class="spinner-border text-primary" role="status"></div>
                    <p class="text-muted mt-3">Loading setup wizard…</p>
                </div>
            </div>`;
            const ok = await ensureDashboardData();
            if (!ok) { navigate('login'); return; }
        } else {
            const ok = await ensureDashboardData();
            if (!ok) { navigate('login'); return; }
        }

        // The HOA's own database does not exist until provisioning has finished, so the
        // wizard has nothing to talk to yet. The dashboard shows progress instead.
        if (['pending_verification', 'pending_provisioning'].includes(state.tenant?.status)) {
            navigate('dashboard');
            return;
        }

        const safeName = sanitizeHTML(state.user?.name || '');

        // Initialize SaasWizard with our helpers
        SaasWizard.init(apiCall, showToast, (hash) => {
            if (hash === 'dashboard') state.dashboardData = null;
            navigate(hash);
        }, () => state.csrfToken);

        container.innerHTML = `
        <div class="saas-dashboard-bg">
            ${renderDashboardNav(safeName, 'wizard')}
            <div class="container py-4 py-md-5" id="wizard-container"></div>
        </div>`;
        bindLogout();

        const wizContainer = document.getElementById('wizard-container');
        if (wizContainer) await SaasWizard.render(wizContainer);
    }

    function renderDashboardPage(container) { // NOSONAR — large render function
        if (!state.user || !state.dashboardData) {
            container.innerHTML = `
            <div class="saas-auth-bg">
                <div class="container py-5 text-center">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Loading dashboard…</span>
                    </div>
                    <p class="text-muted mt-3">Loading your dashboard…</p>
                </div>
            </div>`;
            ensureDashboardData().then(ok => {
                if (ok) renderDashboardPage(container);
                else navigate('login');
            });
            return;
        }

        const user   = state.user;
        const tenant = state.tenant;
        const dd     = state.dashboardData || {};
        const sub    = dd.subscription_summary;
        const stats  = dd.stats || {};
        const status   = tenant?.status || 'pending_verification';
        const cfg      = STATUS_CONFIG[status] || STATUS_CONFIG['pending_verification'];
        const safeName = sanitizeHTML(user.full_name);
        const safeHoa  = sanitizeHTML(tenant?.hoa_name || '');
        const safePlan = sanitizeHTML(tenant?.plan || 'trial');

        // ── Pre-active statuses (verification, provisioning) ──
        if (['pending_verification', 'pending_provisioning'].includes(status)) {
            container.innerHTML = `
            <div class="saas-dashboard-bg">
                ${renderDashboardNav(safeName, 'dashboard')}
                <div class="container py-4 py-md-5">
                    <div class="dash-welcome mb-4">
                        <h3>Welcome, ${safeName}</h3>
                        <p>${safeHoa}</p>
                    </div>
                    <div class="row justify-content-center">
                        <div class="col-12 col-md-8 col-lg-6">
                            <div class="dash-card">
                                <div class="dash-card-body text-center py-5">
                                    <div class="mb-3">
                                        <i class="bi ${cfg.icon} fs-1 text-${cfg.color}"></i>
                                    </div>
                                    <h5 class="fw-bold mb-2">${sanitizeHTML(cfg.label)}</h5>
                                    <p class="text-muted mb-4">${sanitizeHTML(cfg.message)}</p>
                                    ${status === 'pending_provisioning'
                                        ? `<div id="provision-status" role="status" aria-live="polite">${provisionStatusHTML(dd.provisioning)}</div>
                                           <button type="button" class="btn btn-success mt-4" disabled>
                                               <i class="bi bi-magic me-1"></i>Start setup wizard
                                           </button>
                                           <div class="form-text mt-2">The setup wizard opens up as soon as your HOA system is ready.</div>`
                                        : (cfg.action || '')}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>`;
            bindLogout();
            if (status === 'pending_provisioning') startProvisionPolling(container);
            return;
        }

        // ── Suspended / cancelled banner ──
        let alertBanner = '';
        if (status === 'suspended') {
            alertBanner = `<div class="alert alert-danger border-0 d-flex align-items-center gap-2 mb-4">
                <i class="bi bi-slash-circle fs-5"></i>
                <div><strong>Account Suspended</strong> — Please contact support to restore access.</div>
            </div>`;
        } else if (status === 'cancelled') {
            alertBanner = `<div class="alert alert-secondary border-0 d-flex align-items-center gap-2 mb-4">
                <i class="bi bi-x-circle fs-5"></i>
                <div><strong>Account Cancelled</strong> — Your subscription has been cancelled.
                    ${sub ? ` Access continues until ${formatDate(sub.current_period_end)}.` : ''}</div>
            </div>`;
        } else if (!sub) {
            const trialDays = Number.parseInt(dd.trial_days_left) || 0;
            if (trialDays > 0) {
                alertBanner = `<div class="alert alert-info border-0 d-flex align-items-center justify-content-between gap-2 mb-4">
                    <div>
                        <i class="bi bi-clock-history fs-5 me-1"></i>
                        <strong>Free Trial — ${trialDays} day${trialDays === 1 ? '' : 's'} remaining</strong> — Subscribe to a plan to extend access by 15 days.
                    </div>
                    <a href="#billing" class="btn btn-primary btn-sm fw-semibold">
                        <i class="bi bi-credit-card me-1"></i>View Plans
                    </a>
                </div>`;
            } else {
                alertBanner = `<div class="alert alert-warning border-0 d-flex align-items-center justify-content-between gap-2 mb-4">
                    <div>
                        <i class="bi bi-exclamation-triangle fs-5 me-1"></i>
                        <strong>Trial Expired</strong> — Subscribe to a plan to restore access to your HOA system.
                    </div>
                    <a href="#billing" class="btn btn-warning btn-sm fw-semibold">
                        <i class="bi bi-credit-card me-1"></i>Subscribe Now
                    </a>
                </div>`;
            }
        }

        // ── Subscription status pill ──
        const subStatus = sub?.status || 'none';
        /** @param {string} s */
        function subStatusLabel(s) {
            const labels = { active: 'Active', trialing: 'Trial', past_due: 'Past Due', cancelled: 'Cancelled' };
            return labels[s] || sanitizeHTML(s);
        }
        let subStatusPill;
        if (sub) {
            subStatusPill = `<span class="dash-status-pill ${subStatus}">
                   <i class="bi bi-circle-fill" style="font-size:0.5rem"></i> ${subStatusLabel(subStatus)}
               </span>`;
        } else if (Number.parseInt(dd.trial_days_left) > 0) {
            subStatusPill = '<span class="dash-status-pill trialing"><i class="bi bi-circle-fill" style="font-size:0.5rem"></i> Free Trial</span>';
        } else {
            subStatusPill = '<span class="dash-status-pill cancelled"><i class="bi bi-circle-fill" style="font-size:0.5rem"></i> Trial Expired</span>';
        }

        // ── Stat cards ──
        const trialDaysLeft = Number.parseInt(dd.trial_days_left) || 0;
        const subDaysLeft = sub?.days_remaining ?? 0;
        const isOnTrial = !sub || sub.status === 'trialing';
        let trialHTML;
        if (isOnTrial) {
            const dangerClass = trialDaysLeft <= 3 ? 'text-danger' : '';
            const trialMsg = sub ? 'Subscribe to extend +15 days' : '14-day free trial';
            trialHTML = `<div class="dash-stat-label">Trial remaining</div>
               <div class="dash-stat-value ${dangerClass}">${trialDaysLeft}<small class="fs-6 fw-normal text-muted ms-1">days</small></div>
               <div class="text-muted small">${trialMsg}</div>`;
        } else {
            trialHTML = `<div class="dash-stat-label">Period remaining</div>
               <div class="dash-stat-value">${subDaysLeft}<small class="fs-6 fw-normal text-muted ms-1">days</small></div>`;
        }

        const propCount = stats.property_count || 0;
        const maxProp = stats.max_properties || 0;
        const propPct = maxProp > 0 ? Math.min(100, Math.round((propCount / maxProp) * 100)) : 0;
        let propBarColor = '#22c55e';
        if (propPct >= 90) propBarColor = '#ef4444';
        else if (propPct >= 70) propBarColor = '#f59e0b';

        const totalPaid = Number.parseFloat(stats.total_paid || 0);
        const payCount = stats.payment_count || 0;

        // ── Quick actions ──
        const safeUrl = sanitizeHTML(tenant?.instance_url || '');
        const wizardDone = dd.wizard_completed === true;
        const hasActiveSub = sub && (sub.status === 'active' || sub.status === 'trialing');
        const hasActiveTrial = (Number.parseInt(dd.trial_days_left) || 0) > 0;
        const canAccessHoa = hasActiveSub || hasActiveTrial;
        const quickActions = [];
        if (status === 'active' && safeUrl && canAccessHoa && wizardDone) {
            quickActions.push({
                icon: 'bi-box-arrow-up-right', bg: 'bg-success bg-opacity-10 text-success',
                label: 'Open HOA System', desc: 'Access your management portal',
                href: safeUrl, external: true,
            });
        } else if (status === 'active' && safeUrl && canAccessHoa && !wizardDone) {
            quickActions.push({
                icon: 'bi-gear-wide-connected', bg: 'bg-info bg-opacity-10 text-info',
                label: 'Complete Setup', desc: 'Finish the setup wizard to access your HOA system',
                href: '#wizard',
            });
        }
        quickActions.push({
            icon: 'bi-credit-card', bg: 'bg-primary bg-opacity-10 text-primary',
            label: 'Manage Billing', desc: 'Invoices, payments & subscription',
            href: '#billing',
        });
        if (sub?.status === 'trialing') {
            quickActions.push({
                icon: 'bi-rocket-takeoff', bg: 'bg-warning bg-opacity-10 text-warning',
                label: 'Complete Payment', desc: 'Finish payment to activate your plan',
                href: '#billing',
            });
        }

        // ── Recent payments mini-table ──
        const recentPay = dd.recent_payments || [];
        const payStatusBadge = (s) => {
            const map = { pending:'warning', processing:'info', paid:'success', failed:'danger', refunded:'secondary' };
            return `<span class="badge bg-${map[s] || 'secondary'} bg-opacity-75">${sanitizeHTML(s)}</span>`;
        };
        const payPropCount = (p) => (p.property_count !== null && p.property_count !== undefined && p.property_count !== '')
            ? Number(p.property_count).toLocaleString() : '—';
        const payRows = recentPay.length > 0
            ? recentPay.map(p => `
                <tr>
                    <td class="text-muted">${formatDate(p.paid_at || p.created_at)}</td>
                    <td class="fw-medium">${formatCurrency(p.amount)}</td>
                    <td class="text-center">${payPropCount(p)}</td>
                    <td>${payStatusBadge(p.status)}</td>
                    <td>${p.invoice_id ? `<a href="${API_BASE}?action=download_invoice&payment_id=${encodeURIComponent(p.id)}" class="btn btn-sm btn-outline-primary py-0 px-1" title="Download invoice"><i class="bi bi-file-earmark-pdf"></i></a>` : ''}</td>
                </tr>`).join('')
            : `<tr><td colspan="5" class="text-center text-muted py-3">No payments yet</td></tr>`;

        // ── Account info ──
        const memberSince = tenant?.created_at
            ? new Date(tenant.created_at).toLocaleDateString('en-PH', { year:'numeric', month:'long', day:'numeric' })
            : '—';

        // ── Instance credentials (for active tenants with active subscription + completed wizard) ──
        let credentialsCard = '';
        if (status === 'active' && safeUrl && canAccessHoa && wizardDone) {
            const safeLogin = sanitizeHTML(tenant.admin_login || user.email);
            credentialsCard = `
            <div class="dash-card">
                <div class="dash-card-header">
                    <h6><i class="bi bi-key me-2 text-primary"></i>HOA System Access</h6>
                    <a href="${safeUrl}" target="_blank" rel="noopener" class="btn btn-sm btn-success">
                        <i class="bi bi-box-arrow-up-right me-1"></i>Open
                    </a>
                </div>
                <div class="dash-card-body">
                    <div class="dash-info-row">
                        <span class="label">Instance URL</span>
                        <a href="${safeUrl}" target="_blank" rel="noopener" class="value text-primary text-decoration-none">${safeUrl}</a>
                    </div>
                    <div class="dash-info-row">
                        <span class="label">Username</span>
                        <span class="value"><code>${safeLogin}</code></span>
                    </div>
                    <div class="dash-info-row">
                        <span class="label">Password</span>
                        <span class="value text-muted">Same as your HOA PH password</span>
                    </div>
                </div>
            </div>`;
        }

        container.innerHTML = `
        <div class="saas-dashboard-bg">
            ${renderDashboardNav(safeName, 'dashboard')}
            <div class="container py-4 py-md-5">

                <!-- Welcome Banner -->
                <div class="dash-welcome mb-4">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                        <div>
                            <h3>${dd.first_visit ? 'Welcome' : 'Welcome back'}, ${safeName}</h3>
                            <p><i class="bi bi-building me-1"></i>${safeHoa} &mdash; <span class="text-capitalize">${safePlan}</span> plan ${subStatusPill}</p>
                        </div>
                        ${(() => {
                            if (status === 'active' && safeUrl && canAccessHoa && wizardDone) {
                                return `<a href="${safeUrl}" target="_blank" rel="noopener"
                           class="btn btn-light btn-lg fw-semibold text-success">
                            <i class="bi bi-box-arrow-up-right me-2"></i>Open HOA System
                        </a>`;
                            }
                            if (status === 'active' && safeUrl && canAccessHoa) {
                                return `<a href="#wizard"
                           class="btn btn-light btn-lg fw-semibold text-info">
                            <i class="bi bi-gear-wide-connected me-2"></i>Complete Setup Wizard
                        </a>`;
                            }
                            return '';
                        })()}
                    </div>
                </div>

                ${alertBanner}

                <!-- Stat Cards -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="dash-stat-card">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="dash-stat-icon bg-primary bg-opacity-10 text-primary">
                                    <i class="bi bi-calendar-check"></i>
                                </div>
                            </div>
                            ${trialHTML}
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="dash-stat-card">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="dash-stat-icon bg-success bg-opacity-10 text-success">
                                    <i class="bi bi-houses"></i>
                                </div>
                            </div>
                            <div class="dash-stat-label">Properties</div>
                            <div class="dash-stat-value">${propCount}<small class="fs-6 fw-normal text-muted ms-1">/ ${maxProp || '∞'}</small></div>
                            <p class="text-muted small mb-0 mt-1">Community includes 500 properties at the flat price. Above that, the per-property add-on applies. 999,999 is the system maximum, not your bill.</p>
                            ${maxProp > 0 ? `
                            <div class="property-usage-bar">
                                <div class="bar" style="width:${propPct}%;background:${propBarColor}"></div>
                            </div>` : ''}
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="dash-stat-card">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="dash-stat-icon bg-info bg-opacity-10 text-info">
                                    <i class="bi bi-receipt"></i>
                                </div>
                            </div>
                            <div class="dash-stat-label">Rate</div>
                            <div class="dash-stat-value" style="font-size:1.4rem">${sub ? formatCurrency((() => { const m = {'quarterly':3,'annual':12}; const mo = m[sub.billing_cycle]||1; const mp = maxProp || 100; return (Number.parseFloat(sub.amount)/(mp*mo)).toFixed(2); })()) : '—'}</div>
                            <div class="text-muted small">per property / mo</div>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="dash-stat-card">
                            <div class="d-flex align-items-center gap-3 mb-2">
                                <div class="dash-stat-icon bg-warning bg-opacity-10 text-warning">
                                    <i class="bi bi-cash-stack"></i>
                                </div>
                            </div>
                            <div class="dash-stat-label">Total Paid</div>
                            <div class="dash-stat-value" style="font-size:1.4rem">${formatCurrency(totalPaid)}</div>
                            <div class="text-muted small">${payCount} payment${payCount === 1 ? '' : 's'}</div>
                        </div>
                    </div>
                </div>

                <div class="row g-4">
                    <!-- Left Column -->
                    <div class="col-12 col-lg-8">
                        ${credentialsCard ? `<div class="mb-4">${credentialsCard}</div>` : ''}

                        <!-- Recent Payments -->
                        <div class="dash-card mb-4">
                            <div class="dash-card-header">
                                <h6><i class="bi bi-cash-stack me-2 text-primary"></i>Recent Payments</h6>
                                <a href="#billing" class="btn btn-sm btn-outline-primary">View All</a>
                            </div>
                            <div class="dash-card-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col">Date</th>
                                                <th scope="col">Amount</th>
                                                <th scope="col" class="text-center">Properties</th>
                                                <th scope="col">Status</th>
                                                <th scope="col">Invoice</th>
                                            </tr>
                                        </thead>
                                        <tbody>${payRows}</tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- Account Details -->
                        <div class="dash-card">
                            <div class="dash-card-header">
                                <h6><i class="bi bi-person-circle me-2 text-primary"></i>Account Details</h6>
                            </div>
                            <div class="dash-card-body">
                                <div class="row">
                                    <div class="col-sm-6">
                                        <div class="dash-info-row">
                                            <span class="label">Full Name</span>
                                            <span class="value">${safeName}</span>
                                        </div>
                                        <div class="dash-info-row">
                                            <span class="label">Email</span>
                                            <span class="value">${sanitizeHTML(user.email)}</span>
                                        </div>
                                        <div class="dash-info-row">
                                            <span class="label">Role</span>
                                            <span class="value text-capitalize">${sanitizeHTML(user.role)}</span>
                                        </div>
                                    </div>
                                    <div class="col-sm-6">
                                        <div class="dash-info-row">
                                            <span class="label">HOA Name</span>
                                            <span class="value">${safeHoa}</span>
                                        </div>
                                        <div class="dash-info-row">
                                            <span class="label">Plan</span>
                                            <span class="value text-capitalize">${safePlan}</span>
                                        </div>
                                        <div class="dash-info-row">
                                            <span class="label">Member Since</span>
                                            <span class="value">${memberSince}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Right Column — Quick Actions -->
                    <div class="col-12 col-lg-4">
                        <div class="dash-card">
                            <div class="dash-card-header">
                                <h6><i class="bi bi-lightning me-2 text-warning"></i>Quick Actions</h6>
                            </div>
                            <div class="dash-card-body d-flex flex-column gap-2">
                                ${quickActions.map(a => `
                                <a href="${a.external ? sanitizeHTML(a.href) : a.href}"
                                   class="dash-quick-action"
                                   ${a.external ? 'target="_blank" rel="noopener"' : ''}>
                                    <div class="qa-icon ${a.bg}"><i class="bi ${a.icon}"></i></div>
                                    <div>
                                        <div class="qa-label">${sanitizeHTML(a.label)}</div>
                                        <p class="qa-desc">${sanitizeHTML(a.desc)}</p>
                                    </div>
                                    <i class="bi bi-chevron-right ms-auto text-muted"></i>
                                </a>`).join('')}
                            </div>
                        </div>

                        ${sub ? `
                        <!-- Subscription Summary -->
                        <div class="dash-card mt-4">
                            <div class="dash-card-header">
                                <h6><i class="bi bi-credit-card me-2 text-primary"></i>Subscription</h6>
                                ${subStatusPill}
                            </div>
                            <div class="dash-card-body">
                                <div class="dash-info-row">
                                    <span class="label">Plan</span>
                                    <span class="value text-capitalize">${sanitizeHTML(sub.plan)}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Cycle</span>
                                    <span class="value text-capitalize">${sanitizeHTML(sub.billing_cycle)}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Rate</span>
                                    <span class="value">${(() => { const m = {'quarterly':3,'annual':12}; const mo = m[sub.billing_cycle]||1; const mp = maxProp || 100; return formatCurrency((Number.parseFloat(sub.amount)/(mp*mo)).toFixed(2)); })()}/prop/mo</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Renews</span>
                                    <span class="value">${formatDate(sub.current_period_end)}</span>
                                </div>
                                <a href="#billing" class="btn btn-outline-primary btn-sm w-100 mt-3">
                                    Manage Subscription <i class="bi bi-arrow-right ms-1"></i>
                                </a>
                            </div>
                        </div>` : `
                        <div class="dash-card mt-4">
                            <div class="dash-card-body text-center py-4">
                                <i class="bi bi-credit-card-2-front fs-1 text-muted mb-2 d-block"></i>
                                <p class="text-muted small mb-3">No active subscription</p>
                                <a href="#billing" class="btn btn-primary btn-sm">View Plans</a>
                            </div>
                        </div>`}
                    </div>
                </div>
            </div>
        </div>`;

        bindLogout();
    }

    // ─── Billing page ─────────────────────────────────────────────────────────

    async function renderBillingPage(container, query = {}) {
        // Ensure user data is loaded
        if (!state.user) {
            container.innerHTML = `
            <div class="saas-auth-bg">
                <div class="container py-5 text-center">
                    <div class="spinner-border text-primary" role="status"></div>
                    <p class="text-muted mt-3">Loading billing…</p>
                </div>
            </div>`;
            const ok = await ensureDashboardData();
            if (!ok) { navigate('login'); return; }
        }

        // Handle payment success/cancelled from checkout redirect
        if (query.payment === 'success') {
            showToast('Payment successful! Your subscription has been activated.', 'success');
        } else if (query.payment === 'cancelled') {
            showToast('Payment was cancelled. Cleaning up…', 'warning');
            await apiCall('cancel_pending_checkout', {}, 'POST');
        }

        const safeName = sanitizeHTML(state.user.full_name);

        container.innerHTML = `
        <div class="saas-dashboard-bg">
            ${renderDashboardNav(safeName, 'billing')}
            <div class="container py-4 py-md-5">
                <h4 class="fw-bold mb-4"><i class="bi bi-credit-card me-2"></i>Billing & Subscription</h4>
                <div id="billing-subscription-section">
                    <div class="text-center py-4">
                        <div class="spinner-border text-primary" role="status"></div>
                        <p class="text-muted mt-2 small">Loading subscription…</p>
                    </div>
                </div>
                <div id="billing-payment-methods-section" class="mt-4"></div>
                <div id="billing-payments-section" class="mt-4"></div>
            </div>
        </div>`;

        bindLogout();

        // Load billing data in parallel
        const [subResult, payResult, pmResult] = await Promise.all([
            apiGetSubscription(),
            apiGetPayments(),
            apiGetPaymentMethods(),
        ]);

        if (subResult?.status === 'success') {
            state.subscription = subResult.data.subscription;
            state.billingOptions = subResult.data.billing_options;
            renderSubscriptionCard(document.getElementById('billing-subscription-section'), subResult.data);
        } else {
            document.getElementById('billing-subscription-section').innerHTML =
                `<div class="alert alert-warning">Could not load subscription data.</div>`;
        }

        if (pmResult?.status === 'success') {
            renderPaymentMethodsCard(document.getElementById('billing-payment-methods-section'), pmResult.data);
        }

        if (payResult?.status === 'success') {
            state.payments = payResult.data.payments;
            renderPaymentsCard(document.getElementById('billing-payments-section'), payResult.data);
        }
    }

    function renderSubscriptionCard(el, data) {
        const sub = data.subscription;
        const options = data.billing_options || [];

        if (!sub) {
            // No subscription — Community plan, server-driven flat-fee + tail-tier breakdown.
            const trialDaysLeft = data.trial_days_left || 0;
            const propertyCount = Math.max(1, data.actual_property_count || 1);
            const breakdown = data.pricing_breakdown || { rows: [], monthly_total: '0.00', effective_per_property: '0.00' };
            const migrationCredit = data.migration_credit || { months_available: 0, eligible: false, min_properties: 100, redeemed_at: null };

            // Build trial banner
            let trialBannerHTML = '';
            if (trialDaysLeft > 0) {
                trialBannerHTML = `
                <div class="alert alert-info border-0 mb-4" role="status">
                    <div class="d-flex align-items-center">
                        <div>
                            <i class="bi bi-gift me-1" aria-hidden="true"></i>
                            <strong>Free Trial</strong> — You have <strong>${trialDaysLeft} day${trialDaysLeft !== 1 ? 's' : ''}</strong> remaining.
                            Subscribe to the Community plan any time to lock in your rate.
                        </div>
                    </div>
                </div>`;
            } else {
                trialBannerHTML = `
                <div class="alert alert-warning border-0 mb-4" role="alert">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
                    <strong>Trial Expired</strong> — Subscribe to continue using HOA PH.
                </div>`;
            }

            const COMMUNITY_PLAN = {
                label: 'Community',
                tagline: 'One simple plan. Every feature included.',
                features: [
                    'Property & owner management',
                    'Billing, invoicing & POS',
                    'Statement of Account (SOA)',
                    'Automated late penalties & arrears',
                    'Homeowner Portal',
                    'Guard Gate Portal with QR Ph passes',
                    'Concerns, violations & expense tracking',
                    'Vehicle stickers & gate passes',
                    'Construction permits, bonds & refunds',
                    'Full accounting suite (COA, journals, fund transfers)',
                    'Budget, P&L, Balance Sheet & Cash Flow',
                    'Facility bookings & maintenance dashboard',
                    'DHSUD regulatory reports',
                    'Up to 5 linked HOAs under one account',
                    'Cloud hosting, SSL & daily backups',
                    'PayMongo QR Ph payments',
                    'Priority support',
                ],
            };
            const CYCLE_META = {
                monthly:   { label: 'Monthly',   note: '',           desc: 'Pay month to month. Flexible — cancel any time.' },
                quarterly: { label: 'Quarterly', note: ' (10% off)', desc: 'Pay every 3 months and save 10% versus monthly billing.' },
                annual:    { label: 'Annual',    note: ' (20% off)', desc: 'Pay once a year. Best value — save 20% versus monthly billing.' },
            };

            const state = { cycle: 'monthly', migrationApplied: migrationCredit.months_available > 0 };

            // Resolve cycle pricing from the server-provided options
            function resolveCyclePricing(cycle) {
                const opt = options.find(o => o.plan === 'community' && o.billing_cycle === cycle);
                const monthlyTotal = breakdown.monthly_total;
                const cycleMonthsMap = { quarterly: 3, annual: 12 };
                const months = cycleMonthsMap[cycle] || 1;
                const cycleDiscountsMap = { monthly: 0, quarterly: 10, annual: 20 };
                const discountPct = cycleDiscountsMap[cycle];
                const grossCycle = (Number.parseFloat(monthlyTotal) * months);
                const discountAmount = grossCycle * (discountPct / 100);
                const finalAmount = (grossCycle - discountAmount).toFixed(2);
                return {
                    monthlyTotal,
                    grossCycle: grossCycle.toFixed(2),
                    finalAmount,
                    discountPct,
                    cycleLabel: CYCLE_META[cycle]?.label || cycle,
                    flatBaseFee: opt?.flat_base_fee || '349.00',
                    flatBaseProperties: opt?.flat_base_properties || 500,
                };
            }

            function buildBreakdownHTML() {
                const rows = breakdown.rows || [];
                if (!rows.length) return '';
                return `<div class="alert alert-light mb-3 border" role="region" aria-label="Pricing breakdown">
                    <p class="mb-2 fw-semibold small text-muted"><i class="bi bi-calculator me-1" aria-hidden="true"></i>Pricing breakdown for ${propertyCount.toLocaleString()} propert${propertyCount === 1 ? 'y' : 'ies'}</p>
                    <ul class="list-unstyled mb-2 small">
                        ${rows.map(r => `
                            <li class="d-flex justify-content-between align-items-center border-bottom py-1">
                                <span>${sanitizeHTML(r.label)} <span class="text-muted">(${Number(r.count).toLocaleString()} ${r.count === 1 ? 'unit' : 'units'}${r.rate === 'flat' ? '' : ` × ${formatCurrency(r.rate)}`})</span></span>
                                <span class="fw-semibold">${formatCurrency(r.amount)}</span>
                            </li>`).join('')}
                    </ul>
                    <div class="d-flex justify-content-between fw-bold pt-1 small">
                        <span>Monthly total</span>
                        <span class="text-primary">${formatCurrency(breakdown.monthly_total)}</span>
                    </div>
                    <div class="text-muted mt-1" style="font-size:0.78rem">
                        <i class="bi bi-info-circle me-1" aria-hidden="true"></i>Effective rate: ${formatCurrency(breakdown.effective_per_property)}/property/month before cycle discount
                    </div>
                </div>`;
            }

            function buildSummaryHTML(p) {
                let creditNote = '';
                if (migrationCredit.months_available > 0) {
                    const creditMonths = migrationCredit.months_available;
                    const cycleMonthsMap = { quarterly: 3, annual: 12 };
                    const months = cycleMonthsMap[state.cycle] || 1;
                    const used = Math.min(creditMonths, months);
                    const monthlyBase = Number.parseFloat(breakdown.monthly_total);
                    const creditAmount = (used * monthlyBase).toFixed(2);
                    const finalAfterCredit = Math.max(0, Number.parseFloat(p.finalAmount) - Number.parseFloat(creditAmount)).toFixed(2);
                    creditNote = `
                        <div class="alert alert-success py-2 px-3 mb-0 small mt-2" role="status">
                            <i class="bi bi-stars me-1" aria-hidden="true"></i>
                            <strong>Migration credit:</strong> ${used} month${used !== 1 ? 's' : ''} (−${formatCurrency(creditAmount)}) will be applied at checkout.
                            <strong class="ms-2">You pay: ${formatCurrency(finalAfterCredit)}</strong>
                            ${creditMonths > used ? `<div class="mt-1 text-muted">${creditMonths - used} month${creditMonths - used !== 1 ? 's' : ''} of credit will roll over to your next invoice.</div>` : ''}
                        </div>`;
                }
                return `<div class="card bg-light border-0 mb-4">
                    <div class="card-body p-3">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="text-muted small">Monthly Cost</div>
                                <div class="fs-5 fw-bold text-primary">${formatCurrency(p.monthlyTotal)}</div>
                                <div class="text-muted small">${propertyCount.toLocaleString()} propert${propertyCount === 1 ? 'y' : 'ies'} · all features included</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">${p.cycleLabel} Cost</div>
                                <div class="fs-5 fw-bold text-primary">${formatCurrency(p.finalAmount)}</div>
                                ${p.discountPct ? `<div class="text-muted small"><s>${formatCurrency(p.grossCycle)}</s> <span class="badge bg-success">${p.discountPct}% off</span></div>` : ''}
                            </div>
                        </div>
                        ${creditNote}
                    </div>
                </div>`;
            }

            function buildMigrationCreditHTML() {
                if (migrationCredit.months_available > 0) {
                    return `<div class="alert alert-success border-0 mb-4 d-flex align-items-center" role="status">
                        <i class="bi bi-check-circle-fill me-2 fs-5" aria-hidden="true"></i>
                        <div>
                            <strong>Migration credit applied!</strong> ${migrationCredit.months_available} month${migrationCredit.months_available !== 1 ? 's' : ''} of free Community plan service will be deducted at checkout.
                        </div>
                    </div>`;
                }
                if (migrationCredit.redeemed_at) {
                    return ''; // already used
                }
                const eligible = migrationCredit.eligible;
                const minProps = migrationCredit.min_properties || 100;
                return `<div class="border rounded-3 p-3 mb-4" id="migration-credit-block">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <strong><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>Switching from another platform?</strong>
                            <div class="text-muted small">Get <strong>3 months free</strong> with code <code>SWITCH2HOAPH</code>. Requires ${minProps}+ properties (you have ${propertyCount.toLocaleString()}).</div>
                        </div>
                        <button type="button" class="btn btn-link btn-sm p-0 ms-2" id="btn-toggle-migration-input" aria-expanded="false" aria-controls="migration-input-wrap">
                            Have a code?
                        </button>
                    </div>
                    <div id="migration-input-wrap" class="d-none">
                        <div class="input-group input-group-sm">
                            <input type="text" class="form-control text-uppercase" id="migration-code-input"
                                   placeholder="SWITCH2HOAPH" maxlength="32"
                                   aria-label="Promo code"
                                   ${eligible ? '' : 'disabled'}>
                            <button class="btn btn-outline-success" type="button" id="btn-apply-migration-code" ${eligible ? '' : 'disabled'}>
                                Apply
                            </button>
                        </div>
                        ${!eligible ? `<div class="text-muted small mt-2"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>You need at least ${minProps} properties to redeem this code.</div>` : ''}
                        <div id="migration-code-feedback" class="small mt-2" aria-live="polite"></div>
                    </div>
                </div>`;
            }

            function renderPlanSelection() {
                const cm = CYCLE_META[state.cycle];
                const p  = resolveCyclePricing(state.cycle);

                el.innerHTML = `
                ${trialBannerHTML}
                <div class="card border-0 shadow-sm">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center justify-content-between mb-1">
                            <h5 class="fw-semibold mb-0">Subscribe to the Community Plan</h5>
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle">${formatCurrency(p.flatBaseFee)} base · up to ${Number(p.flatBaseProperties).toLocaleString()} properties</span>
                        </div>
                        <p class="text-muted small mb-4">${COMMUNITY_PLAN.tagline}</p>

                        <!-- Features grid -->
                        <div class="rounded-3 border px-3 py-2 mb-4 small bg-light">
                            <div class="row g-1">
                                ${COMMUNITY_PLAN.features.map(f => `<div class="col-md-6 d-flex align-items-start gap-1"><i class="bi bi-check-circle-fill text-success flex-shrink-0" style="margin-top:2px" aria-hidden="true"></i><span class="text-dark">${sanitizeHTML(f)}</span></div>`).join('')}
                            </div>
                        </div>

                        <!-- Billing cycle selector -->
                        <fieldset class="mb-4">
                            <legend class="form-label fw-semibold mb-2 fs-6">Billing Cycle</legend>
                            <div class="btn-group d-flex gap-2 mb-2" role="group" aria-label="Billing cycle">
                                ${Object.entries(CYCLE_META).map(([key, meta]) =>
                                    `<button type="button" class="btn ${key === state.cycle ? 'btn-primary' : 'btn-outline-primary'} btn-cycle-sel flex-grow-1" data-cycle="${key}" aria-pressed="${key === state.cycle}">${meta.label}${meta.note}</button>`
                                ).join('')}
                            </div>
                            <div class="rounded-3 border px-3 py-2 small bg-light text-secondary">${cm.desc}</div>
                        </fieldset>

                        <!-- Property count + breakdown -->
                        <div class="mb-3">
                            <label class="form-label fw-semibold mb-2">
                                Properties in your HOA: <span class="text-primary">${propertyCount.toLocaleString()}</span>
                            </label>
                            <div class="text-muted small mb-2">
                                <i class="bi bi-info-circle me-1" aria-hidden="true"></i>Counted from your registered properties. Your billing reflects current property count at checkout.
                            </div>
                        </div>

                        ${buildBreakdownHTML()}
                        ${buildSummaryHTML(p)}
                        ${buildMigrationCreditHTML()}

                        <button class="btn btn-primary btn-lg w-100 fw-semibold btn-subscribe-now" type="button" data-cycle="${state.cycle}">
                            <i class="bi bi-qr-code me-1" aria-hidden="true"></i>Subscribe & Pay via QR Ph
                        </button>
                        <div class="text-center text-muted small mt-3">
                            <i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Secure payment via PayMongo · Cancel anytime
                        </div>
                    </div>
                </div>`;

                // Cycle buttons
                el.querySelectorAll('.btn-cycle-sel').forEach(btn => {
                    btn.addEventListener('click', () => {
                        state.cycle = btn.dataset.cycle;
                        renderPlanSelection();
                    });
                });

                // Migration code toggle + apply
                const toggleBtn = el.querySelector('#btn-toggle-migration-input');
                const wrap      = el.querySelector('#migration-input-wrap');
                if (toggleBtn && wrap) {
                    toggleBtn.addEventListener('click', () => {
                        const isHidden = wrap.classList.contains('d-none');
                        wrap.classList.toggle('d-none');
                        toggleBtn.setAttribute('aria-expanded', String(isHidden));
                        if (isHidden) {
                            const input = el.querySelector('#migration-code-input');
                            if (input && !input.disabled) input.focus();
                        }
                    });
                }

                const applyBtn = el.querySelector('#btn-apply-migration-code');
                if (applyBtn) {
                    applyBtn.addEventListener('click', async () => {
                        const input    = el.querySelector('#migration-code-input');
                        const feedback = el.querySelector('#migration-code-feedback');
                        const code = (input?.value || '').trim().toUpperCase();
                        if (!code) {
                            feedback.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>Please enter a promo code.</span>';
                            return;
                        }
                        feedback.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Applying…</span>';
                        setLoading(applyBtn, true);
                        const result = await apiApplyMigrationCredit(code);
                        setLoading(applyBtn, false);
                        if (result?.status === 'success') {
                            feedback.innerHTML = `<span class="text-success"><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>${sanitizeHTML(result.data?.message || 'Credit applied!')}</span>`;
                            showToast('Migration credit applied successfully!', 'success');
                            // Refresh from server so the breakdown shows the credit
                            const fresh = await apiGetSubscription();
                            if (fresh?.status === 'success') {
                                renderSubscriptionCard(el, fresh.data);
                            }
                        } else {
                            feedback.innerHTML = `<span class="text-danger"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>${sanitizeHTML(result?.message || 'Could not apply code.')}</span>`;
                        }
                    });

                    // Allow Enter key in input to trigger apply
                    const codeInput = el.querySelector('#migration-code-input');
                    if (codeInput) {
                        codeInput.addEventListener('keydown', (e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                applyBtn.click();
                            }
                        });
                    }
                }

                // Subscribe button — direct checkout via QR Ph
                const subBtn = el.querySelector('.btn-subscribe-now');
                if (subBtn) {
                    subBtn.addEventListener('click', async () => {
                        const pricing = resolveCyclePricing(state.cycle);
                        if (!confirm(`Subscribe to the Community plan (${pricing.cycleLabel})?\n\nYou will be charged ${formatCurrency(pricing.finalAmount)} and redirected to PayMongo to pay via QR Ph.`)) return;
                        setLoading(subBtn, true);
                        await startCheckout(0, 'community', state.cycle);
                        setLoading(subBtn, false);
                    });
                }
            }

            renderPlanSelection();
            return;
        }

        const trialDaysLeft = sub.free_days_left || sub.days_remaining || 0;
        const statusBadges = {
            trialing: '<span class="badge bg-info text-dark">Free Trial</span>',
            active:   '<span class="badge bg-success">Active</span>',
            past_due: '<span class="badge bg-danger">Past Due</span>',
            cancelled: '<span class="badge bg-secondary">Cancelled</span>',
            expired:  '<span class="badge bg-dark">Expired</span>',
        };

        const trialHTML = sub.status === 'trialing' ? `
            <div class="alert alert-info border-0 mb-4">
                <div class="d-flex align-items-center justify-content-between">
                    <div>
                        <i class="bi bi-gift me-1"></i>
                        <strong>Free Trial</strong> — You have <strong>${trialDaysLeft} day${trialDaysLeft !== 1 ? 's' : ''}</strong> remaining before your first payment is due. No charge until your trial ends.
                    </div>
                    <button class="btn btn-outline-primary btn-sm" id="btn-pay-now">
                        <i class="bi bi-arrow-up-circle me-1"></i>Upgrade Early
                    </button>
                </div>
            </div>` : '';

        const pastDueHTML = sub.status === 'past_due' ? `
            <div class="alert alert-danger border-0 mb-4">
                <i class="bi bi-exclamation-triangle me-1"></i>
                <strong>Payment Overdue</strong> — Your subscription payment failed. Please update your payment method.
                <button class="btn btn-danger btn-sm ms-2" id="btn-pay-now">Pay Now</button>
            </div>` : '';

        // Single Community plan — every feature is included.
        const PLAN_DISPLAY = {
            community: { label: 'Community', color: 'primary', from: '₱349', props: 'Up to 500 properties · then ₱4/₱3 per extra property' },
        };
        const PLAN_FEATURES = {
            community: [
                'All property, billing & accounting modules',
                'Homeowner & Guard Gate portals',
                'Automated penalties, arrears & SOA',
                'Concerns, violations & expense tracking',
                'Construction permits, bonds & refunds',
                'Facility bookings & maintenance dashboard',
                'DHSUD reports & full financial suite',
                'Up to 5 linked HOAs · Priority support',
            ],
        };

        const planKey = 'community';
        const currentPlanDisplay = PLAN_DISPLAY[planKey];

        // Effective monthly base for the current property count (server-computed).
        const monthlyBase = data.pricing_breakdown?.monthly_total || sub.amount || '0.00';
        const effectivePerProp = data.pricing_breakdown?.effective_per_property || '0.00';

        // Per-cycle preview using the server-computed monthly base
        const getCycleAmount = (cycle) => {
            const months = { monthly: 1, quarterly: 3, annual: 12 }[cycle] || 1;
            const discountPct = { monthly: 0, quarterly: 10, annual: 20 }[cycle] || 0;
            const gross = Number.parseFloat(monthlyBase) * months;
            return (gross * (1 - discountPct / 100)).toFixed(2);
        };

        // Migration credit balance
        const migrationCredit = data.migration_credit || { months_available: 0, eligible: false, redeemed_at: null, min_properties: 100 };
        const migrationCreditHTML = (() => {
            if (migrationCredit.months_available > 0) {
                return `<div class="alert alert-success border-0 mb-3 d-flex align-items-center" role="status">
                    <i class="bi bi-stars me-2 fs-5" aria-hidden="true"></i>
                    <div>
                        <strong>${migrationCredit.months_available} month${migrationCredit.months_available !== 1 ? 's' : ''} of migration credit</strong> remaining — automatically applied to your next invoice.
                    </div>
                </div>`;
            }
            return '';
        })();

        // Current plan features block
        const currentFeatures = PLAN_FEATURES[planKey];
        const featuresHTML = `
            <div class="mb-4 p-3 rounded-3 border bg-light">
                <div class="fw-semibold small mb-2"><i class="bi bi-star-fill text-warning me-1" aria-hidden="true"></i>Your ${currentPlanDisplay.label} Plan includes:</div>
                <div class="row g-1">
                    ${currentFeatures.map(f => `<div class="col-sm-6 small"><i class="bi bi-check-circle-fill text-success me-1" aria-hidden="true"></i>${sanitizeHTML(f)}</div>`).join('')}
                </div>
            </div>`;

        // Billing cycle options — show projected total at current property count
        const cycleOptions = ['monthly', 'quarterly', 'annual'].map(c => {
            const isActive = c === sub.billing_cycle;
            const cycleLabels = { monthly: 'Monthly', quarterly: 'Quarterly', annual: 'Annual' };
            const cycleDiscounts = { monthly: 0, quarterly: 10, annual: 20 };
            const label = cycleLabels[c] || c;
            const discount = cycleDiscounts[c];
            const saveBadge = discount > 0 ? `<span class="badge bg-success-subtle text-success border border-success-subtle ms-1" style="font-size:0.65rem">Save ${discount}%</span>` : '';
            const projectedAmount = getCycleAmount(c);
            return `<button type="button" class="btn btn-sm ${isActive ? 'btn-primary' : 'btn-outline-secondary'} me-2 mb-2 btn-cycle-opt"
                            data-cycle="${c}" ${isActive ? 'disabled aria-pressed="true"' : 'aria-pressed="false"'}>
                        ${label}${saveBadge}
                        <br><span class="fw-normal" style="font-size:0.72rem">${formatCurrency(projectedAmount)} per ${c === 'monthly' ? 'month' : (c === 'quarterly' ? 'quarter' : 'year')}</span>
                    </button>`;
        }).join('');

        const cancelledNote = sub.status === 'cancelled'
            ? `<div class="alert alert-secondary border-0 mt-3" role="status">
                   Access continues until <strong>${formatDate(sub.current_period_end)}</strong>.
               </div>` : '';

        // ── Linked HOAs section (Community plan supports up to 5) ─────────
        const linkedHoas = data.linked_hoas || [];
        const maxLinkedHoas = sub.max_linked_hoas || 0;
        const linkedHoasHTML = maxLinkedHoas > 0 ? (() => {
                const canRequest = linkedHoas.length < maxLinkedHoas;
                const statusBadgeMap = {
                    active:               '<span class="badge bg-success">Active</span>',
                    pending_provisioning: '<span class="badge bg-warning text-dark">Pending Setup</span>',
                    suspended:            '<span class="badge bg-danger">Suspended</span>',
                };
                const hoaCards = linkedHoas.map(hoa => {
                    const badge = statusBadgeMap[hoa.status] || `<span class="badge bg-secondary">${sanitizeHTML(hoa.status)}</span>`;
                    const portalLink = hoa.status === 'active' && hoa.slug
                        ? `<a href="https://${sanitizeHTML(hoa.slug)}.hoaph.site" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm mt-2" style="font-size:0.72rem"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open Portal</a>`
                        : '';
                    const pendingNote = hoa.status === 'pending_provisioning'
                        ? `<div class="text-muted mt-1" style="font-size:0.72rem"><i class="bi bi-clock me-1" aria-hidden="true"></i>Our team will reach out within 1-2 business days.</div>`
                        : '';
                    return `<div class="col-md-6">
                        <div class="card border-0 bg-light h-100">
                            <div class="card-body py-2 px-3">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <div class="fw-semibold small">${sanitizeHTML(hoa.hoa_name)}</div>
                                        <div class="text-muted" style="font-size:0.73rem">${hoa.property_count || 0} properties &middot; Added ${formatDate(hoa.created_at)}</div>
                                    </div>
                                    ${badge}
                                </div>
                                ${portalLink}${pendingNote}
                            </div>
                        </div>
                    </div>`;
                }).join('');
                const slotPlural = maxLinkedHoas === 1 ? '' : 's';
                let linkedListHTML;
                if (linkedHoas.length > 0) {
                    linkedListHTML = '<div class="row g-2 mb-3">' + hoaCards + '</div>';
                } else {
                    linkedListHTML = '<p class="text-muted small mb-3"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>No linked HOAs yet. Your Community plan supports up to ' + maxLinkedHoas + ' additional HOA instance' + slotPlural + ' under one subscription.</p>';
                }
                let linkedActionHTML;
                if (canRequest) {
                    linkedActionHTML = '<button type="button" class="btn btn-outline-dark btn-sm" id="btn-request-linked-hoa"><i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Request New Linked HOA</button>';
                } else {
                    linkedActionHTML = '<p class="text-muted small mb-0"><i class="bi bi-check-circle text-success me-1" aria-hidden="true"></i>All ' + maxLinkedHoas + ' linked HOA slot' + slotPlural + ' are in use.</p>';
                }
                return `
                <hr>
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="fw-semibold mb-0"><i class="bi bi-buildings me-2" aria-hidden="true"></i>Linked HOAs</h6>
                    <span class="badge bg-secondary-subtle text-dark border">${linkedHoas.length} / ${maxLinkedHoas} used</span>
                </div>
                ${linkedListHTML}
                ${linkedActionHTML}`;
            })() : '';

        el.innerHTML = `
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h5 class="fw-semibold mb-0">Subscription</h5>
                    ${statusBadges[sub.status] || ''}
                </div>

                ${trialHTML}${pastDueHTML}

                <div class="row mb-4">
                    <div class="col-sm-4">
                        <div class="text-muted small">Plan</div>
                        <div class="fw-semibold"><span class="badge bg-${currentPlanDisplay.color}">${currentPlanDisplay.label}</span></div>
                    </div>
                    <div class="col-sm-4">
                        <div class="text-muted small">Billing Cycle</div>
                        <div class="fw-semibold text-capitalize">${sanitizeHTML(sub.billing_cycle)}</div>
                    </div>
                    <div class="col-sm-4">
                        <div class="text-muted small">Rate</div>
                        <div class="fw-semibold">${sub.status === 'trialing' ? '<span class="text-success">Free (Trial)</span>' : `${formatCurrency(monthlyBase)} / mo<br><span class="text-muted small fw-normal">~${formatCurrency(effectivePerProp)}/property</span>`}</div>
                    </div>
                </div>
                <div class="row mb-4">
                    <div class="col-sm-4">
                        <div class="text-muted small">${sub.status === 'trialing' ? 'Trial Period' : 'Current Period'}</div>
                        <div class="small">${formatDate(sub.current_period_start)} — ${formatDate(sub.current_period_end)}</div>
                    </div>
                    <div class="col-sm-4">
                        <div class="text-muted small">Days Remaining</div>
                        <div class="fw-semibold">${sub.days_remaining} day${sub.days_remaining === 1 ? '' : 's'}</div>
                    </div>
                </div>

                ${['cancelled', 'expired'].includes(sub.status) ? cancelledNote : `
                ${migrationCreditHTML}
                ${featuresHTML}
                <hr>
                <h6 class="fw-semibold mb-3">Change Billing Cycle</h6>
                <p class="text-muted small mb-3">Switch to a longer billing cycle to save more. Your new rate applies at next renewal.</p>
                <div class="mb-4" role="group" aria-label="Billing cycle options">${cycleOptions}</div>

                    ${linkedHoasHTML}

                <hr>
                <div class="text-end">
                    <button type="button" class="btn btn-outline-danger btn-sm" id="btn-cancel-sub">
                        <i class="bi bi-x-circle me-1" aria-hidden="true"></i>Cancel Subscription
                    </button>
                </div>`}
            </div>
        </div>`;

        // Helper: re-fetch subscription data and re-render the card in place
        async function refreshSubscriptionCard() {
            const section = document.getElementById('billing-subscription-section');
            if (!section) return;
            section.innerHTML = `<div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary"></div> Refreshing…</div>`;
            const fresh = await apiGetSubscription();
            if (fresh?.status === 'success') {
                state.subscription = fresh.data.subscription;
                state.billingOptions = fresh.data.billing_options;
                renderSubscriptionCard(section, fresh.data);
            } else {
                section.innerHTML = `<div class="alert alert-warning">Could not reload subscription data.</div>`;
            }
        }

        // Bind actions
        el.querySelectorAll('.btn-cycle-opt:not([disabled])').forEach(btn => {
            btn.addEventListener('click', async () => {
                const cycle = btn.dataset.cycle;
                if (!confirm(`Change billing cycle to ${cycle}? The new rate will apply at your next renewal.`)) return;
                setLoading(btn, true);
                const result = await apiChangeBillingCycle(cycle);
                setLoading(btn, false);
                if (result?.status === 'success') {
                    showToast(result.message, 'success');
                    await refreshSubscriptionCard();
                } else {
                    showToast(result?.message || 'Failed to change billing cycle.', 'danger');
                }
            });
        });

        document.getElementById('btn-pay-now')?.addEventListener('click', () => startCheckout());

        document.getElementById('btn-cancel-sub')?.addEventListener('click', async () => {
            const reason = prompt('Optional: Why are you cancelling?');
            if (reason === null) return; // user clicked Cancel in prompt
            const result = await apiCancelSubscription(reason);
            if (result?.status === 'success') {
                showToast(result.message, 'success');
                await refreshSubscriptionCard();
            } else {
                showToast(result?.message || 'Failed to cancel.', 'danger');
            }
        });

            document.getElementById('btn-request-linked-hoa')?.addEventListener('click', () => {
                // Remove any existing modal
                document.getElementById('modal-linked-hoa-request')?.remove();

                const modalHtml = `
                <div class="modal fade" id="modal-linked-hoa-request" tabindex="-1" aria-labelledby="linkedHoaModalLabel" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title fw-semibold" id="linkedHoaModalLabel"><i class="bi bi-buildings me-2"></i>Request New Linked HOA</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p class="text-muted small mb-3">Our team will provision a new HOA instance and link it to your Community plan account. We will reach out within 1-2 business days.</p>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">HOA Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="linked-hoa-name" placeholder="e.g. Nuvista Phase 2" maxlength="200">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Your Name (Optional)</label>
                                    <input type="text" class="form-control" id="linked-hoa-contact-name" placeholder="e.g. Juan dela Cruz" maxlength="100">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Contact Email (Optional)</label>
                                    <input type="email" class="form-control" id="linked-hoa-contact-email" placeholder="e.g. juan@example.com" maxlength="200">
                                </div>
                                <div id="linked-hoa-form-error" class="alert alert-danger d-none"></div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-dark" id="btn-submit-linked-hoa">
                                    <i class="bi bi-send me-1"></i>Submit Request
                                </button>
                            </div>
                        </div>
                    </div>
                </div>`;
                document.body.insertAdjacentHTML('beforeend', modalHtml);

                const modalEl = document.getElementById('modal-linked-hoa-request');
                const bsModal = new bootstrap.Modal(modalEl);
                bsModal.show();

                modalEl.addEventListener('hidden.bs.modal', () => modalEl.remove());

                document.getElementById('btn-submit-linked-hoa').addEventListener('click', async () => {
                    const hoaName     = inputEl('linked-hoa-name').value.trim();
                    const contactName = inputEl('linked-hoa-contact-name').value.trim();
                    const contactEmail = inputEl('linked-hoa-contact-email').value.trim();
                    const errEl = document.getElementById('linked-hoa-form-error');

                    if (!hoaName || hoaName.length < 2) {
                        errEl.textContent = 'Please enter a valid HOA name (at least 2 characters).';
                        errEl.classList.remove('d-none');
                        return;
                    }
                    errEl.classList.add('d-none');

                    const submitBtn = document.getElementById('btn-submit-linked-hoa');
                    setLoading(submitBtn, true);
                    const result = await apiRequestLinkedHoa(hoaName, contactName, contactEmail);
                    setLoading(submitBtn, false);

                    if (result?.status === 'success') {
                        bsModal.hide();
                        showToast(result.message || 'Request submitted! We will be in touch soon.', 'success');
                    } else {
                        errEl.textContent = result?.message || 'Failed to submit request. Please try again.';
                        errEl.classList.remove('d-none');
                    }
                });
            });
    }

    async function startCheckout(invoiceId = 0, plan = '', cycle = '') {
        showToast('Preparing your subscription…', 'warning');
        const result = await apiCreateCheckout(invoiceId, plan, cycle);
        if (result?.status === 'success') {
            // Migration credit fully covered the subscription — no checkout needed.
            if (result.data?.paid_by_credit) {
                showToast(result.data?.message || 'Subscription activated using your migration credit!', 'success');
                globalThis.setTimeout(() => {
                    globalThis.location.hash = '#billing';
                    globalThis.location.reload();
                }, 1500);
                return;
            }
            // Standard path — redirect to PayMongo for QR Ph payment.
            if (result.data?.checkout_url) {
                globalThis.location.href = result.data.checkout_url;
                return;
            }
        }
        showToast(result?.message || 'Could not create checkout session.', 'danger');
    }

    function renderInvoicesCard(el, data) {
        const invoices = data.invoices || [];
        if (invoices.length === 0) {
            el.innerHTML = `
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h5 class="fw-semibold mb-2"><i class="bi bi-receipt me-2"></i>Invoices</h5>
                    <p class="text-muted mb-0">No invoices yet.</p>
                </div>
            </div>`;
            return;
        }

        const statusBadge = (s) => {
            const map = { draft: 'secondary', pending: 'warning', paid: 'success',
                          overdue: 'danger', cancelled: 'secondary', refunded: 'info', void: 'secondary' };
            return `<span class="badge bg-${map[s] || 'secondary'}">${sanitizeHTML(s)}</span>`;
        };

        const rows = invoices.map(inv => `
            <tr>
                <td class="small">${sanitizeHTML(inv.invoice_number)}</td>
                <td>${formatCurrency(inv.amount)}</td>
                <td>${statusBadge(inv.status)}</td>
                <td class="small">${formatDate(inv.billing_period_start)} — ${formatDate(inv.billing_period_end)}</td>
                <td class="small">${formatDate(inv.due_date)}</td>
                <td class="small">${inv.paid_at ? formatDate(inv.paid_at) : '—'}</td>
                <td>
                    ${inv.status === 'pending' || inv.status === 'overdue'
                        ? `<button class="btn btn-sm btn-primary btn-pay-invoice" data-id="${inv.id}">Pay</button>`
                        : ''}
                    ${inv.status === 'paid'
                        ? `<button class="btn btn-sm btn-outline-danger btn-refund-invoice" data-id="${inv.id}">Refund</button>`
                        : ''}
                </td>
            </tr>`).join('');

        el.innerHTML = `
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <h5 class="fw-semibold mb-3"><i class="bi bi-receipt me-2"></i>Invoices</h5>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Invoice #</th>
                                <th scope="col">Amount</th>
                                <th scope="col">Status</th>
                                <th scope="col">Period</th>
                                <th scope="col">Due</th>
                                <th scope="col">Paid</th>
                                <th scope="col"></th>
                            </tr>
                        </thead>
                        <tbody>${rows}</tbody>
                    </table>
                </div>
            </div>
        </div>`;

        el.querySelectorAll('.btn-pay-invoice').forEach(btn => {
            btn.addEventListener('click', () => startCheckout(Number.parseInt(btn.dataset.id, 10)));
        });

        el.querySelectorAll('.btn-refund-invoice').forEach(btn => {
            btn.addEventListener('click', () => openRefundModal(Number.parseInt(btn.dataset.id, 10)));
        });
    }

    async function openRefundModal(invoiceId) {
        // Remove any existing modal
        document.getElementById('refund-modal')?.remove();

        // Show loading modal
        document.body.insertAdjacentHTML('beforeend', `
        <div class="modal fade" id="refund-modal" tabindex="-1" data-bs-backdrop="static">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header border-0">
                        <h5 class="modal-title fw-semibold"><i class="bi bi-arrow-counterclockwise me-2"></i>Request Refund</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body text-center py-4">
                        <div class="spinner-border text-primary" role="status"></div>
                        <p class="text-muted mt-2 small">Calculating refund amount…</p>
                    </div>
                </div>
            </div>
        </div>`);
        const modalEl = document.getElementById('refund-modal');
        const modal = new bootstrap.Modal(modalEl);
        modal.show();

        const result = await apiGetRefundEstimate(invoiceId);
        if (result?.status !== 'success') {
            modalEl.querySelector('.modal-body').innerHTML = `
                <div class="alert alert-danger mb-0">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    ${sanitizeHTML(result?.message || 'Could not calculate refund.')}
                </div>`;
            return;
        }

        const d = result.data;
        const isFullRefund = d.refund_type === 'full';

        modalEl.querySelector('.modal-body').innerHTML = `
            <div class="text-start">
                ${isFullRefund
                    ? `<div class="alert alert-success border-0 mb-3">
                           <i class="bi bi-check-circle me-1"></i>
                           Payment was made within the 30-day money-back guarantee window — <strong>full refund</strong> applies.
                       </div>`
                    : `<div class="alert alert-warning border-0 mb-3">
                           <i class="bi bi-info-circle me-1"></i>
                           You have used <strong>${d.days_used} of ${d.total_days} days</strong> in this billing period.
                           A prorated deduction applies.
                       </div>`}
                <dl class="row mb-0">
                    <dt class="col-6 text-muted">Original Amount</dt>
                    <dd class="col-6 text-end">${formatCurrency(d.original_amount)}</dd>

                    ${isFullRefund ? '' : `
                    <dt class="col-6 text-muted">Days Used</dt>
                    <dd class="col-6 text-end">${d.days_used} / ${d.total_days} days</dd>

                    <dt class="col-6 text-muted">Deduction</dt>
                    <dd class="col-6 text-end text-danger">-${formatCurrency((Number.parseFloat(d.original_amount) - Number.parseFloat(d.refund_amount)).toFixed(2))}</dd>
                    `}

                    <dt class="col-6 fw-bold border-top pt-2">Refund Amount</dt>
                    <dd class="col-6 text-end fw-bold fs-5 text-success border-top pt-2">${formatCurrency(d.refund_amount)}</dd>
                </dl>

                <div class="mt-3">
                    <label class="form-label fw-semibold small">Reason</label>
                    <select class="form-select form-select-sm" id="refund-reason">
                        <option value="requested_by_customer" selected>Requested by me</option>
                        <option value="duplicate">Duplicate payment</option>
                        <option value="others">Other</option>
                    </select>
                </div>
                <div class="mt-2">
                    <label class="form-label fw-semibold small">Notes <span class="text-muted">(optional)</span></label>
                    <textarea class="form-control form-control-sm" id="refund-notes" rows="2" maxlength="255"
                              placeholder="Any additional details…"></textarea>
                </div>

                <div class="alert alert-secondary border-0 mt-3 mb-0 small">
                    <i class="bi bi-exclamation-circle me-1"></i>
                    Requesting a refund will <strong>cancel your subscription</strong> immediately.
                    This action cannot be undone.
                </div>
            </div>`;

        // Add footer buttons
        modalEl.querySelector('.modal-content').insertAdjacentHTML('beforeend', `
            <div class="modal-footer border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="btn-confirm-refund">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Confirm Refund
                </button>
            </div>`);

        document.getElementById('btn-confirm-refund')?.addEventListener('click', async () => {
            const btn = document.getElementById('btn-confirm-refund');
            const reason = inputEl('refund-reason')?.value || 'requested_by_customer';
            const notes  = inputEl('refund-notes')?.value || '';

            setLoading(btn, true);
            const refResult = await apiRequestRefund(invoiceId, reason, notes);
            setLoading(btn, false);

            if (refResult?.status === 'success') {
                modal.hide();
                showToast(refResult.message, 'success');
                // Refresh billing page sections
                const [invRes, payRes, subRes] = await Promise.all([
                    apiGetInvoices(), apiGetPayments(), apiGetSubscription()
                ]);
                if (invRes?.status === 'success') {
                    renderInvoicesCard(document.getElementById('billing-invoices-section'), invRes.data);
                }
                if (payRes?.status === 'success') {
                    renderPaymentsCard(document.getElementById('billing-payments-section'), payRes.data);
                }
                if (subRes?.status === 'success') {
                    state.subscription = subRes.data.subscription;
                    renderSubscriptionCard(document.getElementById('billing-subscription-section'), subRes.data);
                }
            } else {
                showToast(refResult?.message || 'Refund failed.', 'danger');
            }
        });

        modalEl.addEventListener('hidden.bs.modal', () => modalEl.remove());
    }

    function renderPaymentMethodsCard(el, data) {
        const methods = data.payment_methods || [];
        if (methods.length === 0) {
            el.innerHTML = '';
            return;
        }

        const brandIcons = {
            visa: 'bi-credit-card-2-front', mastercard: 'bi-credit-card-2-front',
            jcb: 'bi-credit-card', amex: 'bi-credit-card-2-back',
        };

        const rows = methods.map(m => {
            const icon = brandIcons[(m.brand || '').toLowerCase()] || 'bi-credit-card';
            const isDefault = Number.parseInt(m.is_default) === 1;
            const isLocked = Number.parseInt(m.is_locked) === 1;
            const exp = m.exp_month && m.exp_year ? `${String(m.exp_month).padStart(2, '0')}/${m.exp_year}` : '';

            let actions = '';
            if (!isDefault) {
                actions += `<button class="btn btn-sm btn-outline-primary btn-set-default-pm" data-id="${m.id}" title="Set as default"><i class="bi bi-star"></i></button> `;
            }
            if (!isLocked) {
                actions += `<button class="btn btn-sm btn-outline-danger btn-remove-pm" data-id="${m.id}" title="Remove"><i class="bi bi-trash"></i></button>`;
            }

            return `
            <div class="d-flex align-items-center justify-content-between p-3 ${isDefault ? 'bg-primary bg-opacity-10 border border-primary border-opacity-25' : 'bg-light border'} rounded-3 mb-2">
                <div class="d-flex align-items-center gap-3">
                    <i class="bi ${icon} fs-4 text-primary"></i>
                    <div>
                        <div class="fw-semibold small">${sanitizeHTML(m.label || 'Card')}</div>
                        <div class="text-muted" style="font-size:0.75rem">
                            ${exp ? `Exp ${exp}` : ''}
                            ${isDefault ? ' <span class="badge bg-primary ms-1">Default</span>' : ''}
                            ${isLocked ? ' <span class="badge bg-warning text-dark ms-1">Locked</span>' : ''}
                        </div>
                    </div>
                </div>
                <div class="d-flex gap-1">${actions}</div>
            </div>`;
        }).join('');

        el.innerHTML = `
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <h5 class="fw-semibold mb-3"><i class="bi bi-wallet2 me-2"></i>Payment Methods</h5>
                ${rows}
            </div>
        </div>`;

        // Bind remove buttons
        el.querySelectorAll('.btn-remove-pm').forEach(btn => {
            btn.addEventListener('click', async () => {
                if (!confirm('Remove this payment method?')) return;
                setLoading(btn, true);
                const result = await apiRemovePaymentMethod(Number.parseInt(btn.dataset.id, 10));
                setLoading(btn, false);
                if (result?.status === 'success') {
                    showToast('Payment method removed.', 'success');
                    const fresh = await apiGetPaymentMethods();
                    if (fresh?.status === 'success') renderPaymentMethodsCard(el, fresh.data);
                } else {
                    showToast(result?.message || 'Failed to remove.', 'danger');
                }
            });
        });

        // Bind set-default buttons
        el.querySelectorAll('.btn-set-default-pm').forEach(btn => {
            btn.addEventListener('click', async () => {
                setLoading(btn, true);
                const result = await apiSetDefaultPaymentMethod(Number.parseInt(btn.dataset.id, 10));
                setLoading(btn, false);
                if (result?.status === 'success') {
                    showToast('Default payment method updated.', 'success');
                    const fresh = await apiGetPaymentMethods();
                    if (fresh?.status === 'success') renderPaymentMethodsCard(el, fresh.data);
                } else {
                    showToast(result?.message || 'Failed to update.', 'danger');
                }
            });
        });
    }

    function renderPaymentsCard(el, data) {
        const payments = data.payments || [];
        if (payments.length === 0) {
            el.innerHTML = `
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4">
                    <h5 class="fw-semibold mb-2"><i class="bi bi-cash-stack me-2"></i>Payment History</h5>
                    <p class="text-muted mb-0">No payments recorded yet. Once you pay via QR Ph, every transaction will appear here.</p>
                </div>
            </div>`;
            return;
        }

        const methodIcons = {
            card: 'bi-credit-card', gcash: 'bi-phone', maya: 'bi-phone',
            grab_pay: 'bi-phone', qrph: 'bi-qr-code', bank_transfer: 'bi-bank',
            over_the_counter: 'bi-shop', manual: 'bi-pencil-square', migration_credit: 'bi-gift'
        };
        const methodLabels = {
            card: 'Card', gcash: 'GCash', maya: 'Maya', grab_pay: 'GrabPay', qrph: 'QR Ph',
            bank_transfer: 'Bank transfer', over_the_counter: 'Over the counter',
            manual: 'Manual', migration_credit: 'Migration credit'
        };
        const statusBadge = (s) => {
            const map = { pending: 'warning', processing: 'info', paid: 'success',
                          failed: 'danger', refunded: 'secondary' };
            return `<span class="badge bg-${map[s] || 'secondary'}">${sanitizeHTML(s)}</span>`;
        };
        const period = (p) => (p.billing_period_start && p.billing_period_end)
            ? `${formatDate(p.billing_period_start)} – ${formatDate(p.billing_period_end)}` : '—';
        const props = (p) => (p.property_count !== null && p.property_count !== undefined && p.property_count !== '')
            ? `${Number(p.property_count).toLocaleString()}` : '—';
        const refCell = (p) => {
            const ref = p.reference_no || '—';
            return `<code class="small text-muted" title="${sanitizeHTML(ref)}">${sanitizeHTML(ref.length > 18 ? ref.slice(0, 18) + '…' : ref)}</code>`;
        };
        const actions = (p) => {
            const inv = p.invoice_id
                ? `<a href="${API_BASE}?action=download_invoice&payment_id=${encodeURIComponent(p.id)}" class="btn btn-sm btn-outline-primary" title="Download invoice (PDF)"><i class="bi bi-file-earmark-pdf"></i></a>`
                : '';
            const rcpt = p.receipt_url
                ? `<a href="${sanitizeHTML(p.receipt_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="View gateway receipt"><i class="bi bi-receipt"></i></a>`
                : '';
            return `<div class="d-flex gap-1 justify-content-end">${inv}${rcpt}</div>`;
        };

        const rows = payments.map(p => `
            <tr>
                <td class="small">${formatDate(p.paid_at || p.created_at)}</td>
                <td class="fw-semibold">${formatCurrency(p.amount)}</td>
                <td class="text-center">${props(p)}</td>
                <td class="small text-muted">${period(p)}</td>
                <td class="small"><i class="bi ${methodIcons[p.payment_method] || 'bi-cash'} me-1"></i>${sanitizeHTML(methodLabels[p.payment_method] || p.payment_method || '—')}</td>
                <td>${refCell(p)}</td>
                <td>${statusBadge(p.status)}</td>
                <td>${actions(p)}</td>
            </tr>`).join('');

        el.innerHTML = `
        <div class="card border-0 shadow-sm">
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h5 class="fw-semibold mb-0"><i class="bi bi-cash-stack me-2"></i>Payment History</h5>
                    <a href="${API_BASE}?action=export_payments" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download me-1"></i>Export CSV</a>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Date paid</th>
                                <th scope="col">Amount</th>
                                <th scope="col" class="text-center">Properties</th>
                                <th scope="col">Billing period</th>
                                <th scope="col">Method</th>
                                <th scope="col">Reference #</th>
                                <th scope="col">Status</th>
                                <th scope="col" class="text-end">Invoice</th>
                            </tr>
                        </thead>
                        <tbody>${rows}</tbody>
                    </table>
                </div>
                <p class="text-muted small mb-0 mt-2">Each transaction has a downloadable PDF invoice showing the properties it covered.</p>
            </div>
        </div>`;
    }

    // ─── API layer ──────────────────────────────────────────────────────────

    const API_BASE = 'php/api.php';

    async function apiCall(action, payload = {}, method = 'POST', callOpts = {}) {
        try {
            let url = `${API_BASE}?action=${encodeURIComponent(action)}`;
            const opts = { method, credentials: /** @type {RequestCredentials} */ ('same-origin'), headers: {} };
            if (method === 'POST') {
                opts.headers['Content-Type'] = 'application/json';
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
            if (data && typeof data === 'object') {
                // Non-enumerable: callers that need the HTTP status can read it; nothing that
                // spreads or serialises a response sees it.
                Object.defineProperty(data, 'httpStatus', { value: resp.status, enumerable: false });
            }
            if (resp.status === 429) {
                // Callers that show the wait inline (resend) pass silent429 to avoid a second, toast message.
                if (!callOpts.silent429) {
                    showToast(data?.message || 'Too many requests. Please wait a moment.', 'warning');
                }
                return data;
            }
            return data;
        } catch (err) {
            console.error('API error:', action, err);
            return { status: 'error', message: 'Network error. Please check your connection.' };
        }
    }

    // Auth APIs
    async function apiRegister(data)   { return apiCall('register', data, 'POST'); }
    async function apiLogin(data)      { return apiCall('login', data, 'POST'); }
    async function apiResend(email)    { return apiCall('resend_verification', { email }, 'POST', { silent429: true }); }
    async function apiLogout()         { return apiCall('logout', {}, 'POST'); }
    // POST keeps the token out of query strings and access logs (the server still accepts GET for old cached pages).
    async function apiVerify(token)    { return apiCall('verify_email', { token }, 'POST'); }
    async function apiGetDashboard()   { return apiCall('get_dashboard', {}, 'GET'); }
    async function apiGetProvisionStatus() { return apiCall('get_provision_status', {}, 'GET'); }

    // Billing APIs
    async function apiGetSubscription()          { return apiCall('get_subscription', {}, 'GET'); }
    async function apiGetInvoices(page = 1)      { return apiCall('get_invoices', { page }, 'GET'); }
    async function apiGetPayments(page = 1)      { return apiCall('get_payments', { page }, 'GET'); }
    async function apiGetPaymentMethods()        { return apiCall('get_payment_methods', {}, 'GET'); }
    async function apiRemovePaymentMethod(id)     { return apiCall('remove_payment_method', { payment_method_id: id }, 'POST'); }
    async function apiSetDefaultPaymentMethod(id) { return apiCall('set_default_payment_method', { payment_method_id: id }, 'POST'); }
    async function apiChangeBillingCycle(cycle)  { return apiCall('change_billing_cycle', { billing_cycle: cycle }, 'POST'); }
    async function apiCancelSubscription(reason) { return apiCall('cancel_subscription', { reason }, 'POST'); }
    async function apiApplyMigrationCredit(code) { return apiCall('apply_migration_credit', { code }, 'POST'); }
        async function apiRequestLinkedHoa(hoaName, contactName, contactEmail) {
            return apiCall('request_linked_hoa', { hoa_name: hoaName, contact_name: contactName, contact_email: contactEmail }, 'POST');
        }
    async function apiCreateCheckout(invoiceId, plan, cycle) {
        const params = { invoice_id: invoiceId || 0 };
        if (plan)  params.plan = plan;
        if (cycle) params.billing_cycle = cycle;
        return apiCall('create_checkout', params, 'POST');
    }
    async function apiValidateCard(plan, cycle) {
        return apiCall('validate_card', { plan, billing_cycle: cycle }, 'POST');
    }
    async function apiGetRefundEstimate(invoiceId) { return apiCall('get_refund_estimate', { invoice_id: invoiceId }, 'GET'); }
    async function apiRequestRefund(invoiceId, reason, notes) {
        return apiCall('request_refund', { invoice_id: invoiceId, reason, notes }, 'POST');
    }

    // Account APIs
    async function apiTogglePortal(enabled)    { return apiCall('toggle_portal', { enabled }, 'POST'); }
    async function apiDeleteAccount(password)  { return apiCall('delete_account', { password }, 'POST'); }
    async function apiChangePassword(current_password, new_password, confirm_password) {
        return apiCall('change_password', { current_password, new_password, confirm_password }, 'POST');
    }
    async function apiUpdateProfile(full_name) { return apiCall('update_profile', { full_name }, 'POST'); }
    async function apiRequestEmailChange(new_email, current_password) {
        return apiCall('request_email_change', { new_email, current_password }, 'POST');
    }
    async function apiConfirmEmailChange(token) { return apiCall('confirm_email_change', { token }, 'GET'); }

    function renderConfirmEmailPage(container, token) {
        container.innerHTML = `
        <div class="container py-5" style="max-width:520px;">
            <div class="card border-0 shadow-sm">
                <div class="card-body p-4 p-md-5 text-center" id="confirm-email-body">
                    <div class="spinner-border text-primary mb-3" role="status"><span class="visually-hidden">Loading…</span></div>
                    <h4 class="fw-semibold mb-2">Confirming your new email…</h4>
                    <p class="text-muted mb-0">One moment please.</p>
                </div>
            </div>
        </div>`;
        const body = container.querySelector('#confirm-email-body');
        if (!token) {
            body.innerHTML = `
                <i class="bi bi-exclamation-triangle text-warning" style="font-size:2.5rem;"></i>
                <h4 class="fw-semibold mt-3 mb-2">Missing confirmation link</h4>
                <p class="text-muted mb-3">This link is incomplete. Please use the button from the email we sent.</p>
                <a href="#login" class="btn btn-primary">Go to Sign In</a>`;
            return;
        }
        apiConfirmEmailChange(token).then(res => {
            if (res?.status === 'success') {
                body.innerHTML = `
                    <i class="bi bi-check-circle-fill text-success" style="font-size:2.5rem;"></i>
                    <h4 class="fw-semibold mt-3 mb-2">Email updated</h4>
                    <p class="text-muted mb-3">${sanitizeHTML(res.message || 'Your email has been changed.')}</p>
                    <a href="#login" class="btn btn-primary">Sign In</a>`;
            } else {
                body.innerHTML = `
                    <i class="bi bi-x-circle-fill text-danger" style="font-size:2.5rem;"></i>
                    <h4 class="fw-semibold mt-3 mb-2">Could not confirm</h4>
                    <p class="text-muted mb-3">${sanitizeHTML(res?.message || 'This link is invalid or has expired.')}</p>
                    <a href="#account" class="btn btn-outline-secondary">Back to Account</a>`;
            }
        });
    }

    // ─── Account page ────────────────────────────────────────────────────────

    async function renderAccountPage(container) { // NOSONAR — large render function
        if (!state.user) {
            container.innerHTML = `
            <div class="saas-auth-bg">
                <div class="container py-5 text-center">
                    <div class="spinner-border text-primary" role="status"></div>
                    <p class="text-muted mt-3">Loading account…</p>
                </div>
            </div>`;
            const ok = await ensureDashboardData();
            if (!ok) { navigate('login'); return; }
        }

        const safeName = sanitizeHTML(state.user.full_name);
        const safeEmail = sanitizeHTML(state.user.email);
        const safeHoa = sanitizeHTML(state.tenant?.hoa_name || '');
        const safePlan = sanitizeHTML(state.tenant?.plan || 'trial');
        const safeRole = sanitizeHTML(state.user.role);
        const tenantStatus = state.tenant?.status || '';
        const isActive = tenantStatus === 'active';
        const isOwner = state.user.role === 'owner';
        const instanceUrl = sanitizeHTML(state.tenant?.instance_url || '');
        const portalEnabled = state.dashboardData?.portal_enabled !== false;

        const memberSince = state.tenant?.created_at
            ? new Date(state.tenant.created_at).toLocaleDateString('en-PH', { year:'numeric', month:'long', day:'numeric' })
            : '—';

        // Check if subscription blocks deletion
        const sub = state.dashboardData?.subscription_summary;
        const hasActiveSub = sub && ['trialing', 'active', 'past_due'].includes(sub.status);

        // Pre-compute portal card values
        const portalBadgeClass = portalEnabled ? 'bg-success' : 'bg-secondary';
        const portalLabel = portalEnabled ? 'Published' : 'Unpublished';
        const portalChecked = portalEnabled ? 'checked' : '';
        const portalUrl = instanceUrl ? `${instanceUrl}/portal/` : '';
        const portalUrlHTML = portalUrl
            ? `Your portal is at <a href="${portalUrl}" target="_blank" rel="noopener" class="text-primary">${portalUrl}</a>`
            : 'Your portal URL will be available when your account is active.';
        const deleteDisabledClass = hasActiveSub ? 'disabled' : '';
        const deleteSubWarning = hasActiveSub
            ? `<div class="alert alert-warning border-0 py-2 px-3 mt-2 small mb-0">
                                    <i class="bi bi-info-circle me-1"></i>
                                    You must cancel your subscription before deleting your account.
                                    <a href="#billing" class="alert-link">Go to Billing</a>
                                </div>`
            : '';

        container.innerHTML = `
        <div class="saas-dashboard-bg">
            ${renderDashboardNav(safeName, 'account')}
            <div class="container py-4 py-md-5" style="max-width:800px">
                <h4 class="fw-bold mb-4"><i class="bi bi-gear me-2"></i>Account Settings</h4>

                <!-- Account Details -->
                <div class="dash-card mb-4">
                    <div class="dash-card-header">
                        <h6><i class="bi bi-person-circle me-2 text-primary"></i>Account Details</h6>
                    </div>
                    <div class="dash-card-body">
                        <div class="row">
                            <div class="col-sm-6">
                                <div class="dash-info-row">
                                    <span class="label">Full Name</span>
                                    <span class="value">${safeName}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Email</span>
                                    <span class="value">${safeEmail}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Role</span>
                                    <span class="value text-capitalize">${safeRole}</span>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="dash-info-row">
                                    <span class="label">HOA Name</span>
                                    <span class="value">${safeHoa}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Plan</span>
                                    <span class="value text-capitalize">${safePlan}</span>
                                </div>
                                <div class="dash-info-row">
                                    <span class="label">Member Since</span>
                                    <span class="value">${memberSince}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Profile & Security -->
                <div class="dash-card mb-4">
                    <div class="dash-card-header">
                        <h6><i class="bi bi-shield-lock me-2 text-primary"></i>Profile &amp; Security</h6>
                    </div>
                    <div class="dash-card-body">
                        <!-- Update name -->
                        <form id="acct-profile-form" class="row g-2 align-items-end mb-4" autocomplete="off">
                            <div class="col-sm-8">
                                <label class="form-label small fw-semibold mb-1">Full name</label>
                                <input type="text" class="form-control" id="acct-fullname" value="${safeName}" maxlength="200" required>
                            </div>
                            <div class="col-sm-4 d-grid">
                                <button type="submit" class="btn btn-outline-primary" id="acct-profile-save">Save name</button>
                            </div>
                            <div class="col-12"><div id="acct-profile-msg" class="small mt-1"></div></div>
                        </form>

                        <hr class="my-3">

                        <!-- Change email -->
                        <form id="acct-email-form" class="row g-2 align-items-end mb-4" autocomplete="off">
                            <div class="col-12"><label class="form-label small fw-semibold mb-1">Account &amp; billing email</label></div>
                            <div class="col-sm-6">
                                <input type="email" class="form-control" id="acct-newemail" placeholder="new@email.com" value="${safeEmail}" required>
                            </div>
                            <div class="col-sm-4">
                                <input type="password" class="form-control" id="acct-email-pass" placeholder="Current password" autocomplete="current-password" required>
                            </div>
                            <div class="col-sm-2 d-grid">
                                <button type="submit" class="btn btn-outline-primary" id="acct-email-save">Update</button>
                            </div>
                            <div class="col-12"><div class="text-muted small mt-1">We'll send a confirmation link to the new address. Your sign-in email changes only after you confirm it.</div></div>
                            <div class="col-12"><div id="acct-email-msg" class="small"></div></div>
                        </form>

                        <hr class="my-3">

                        <!-- Change password -->
                        <form id="acct-password-form" class="row g-2 align-items-end" autocomplete="off">
                            <div class="col-12"><label class="form-label small fw-semibold mb-1">Change password</label></div>
                            <div class="col-sm-4">
                                <input type="password" class="form-control" id="acct-curpass" placeholder="Current password" autocomplete="current-password" required>
                            </div>
                            <div class="col-sm-4">
                                <input type="password" class="form-control" id="acct-newpass" placeholder="New password" autocomplete="new-password" minlength="8" required>
                            </div>
                            <div class="col-sm-4">
                                <input type="password" class="form-control" id="acct-confpass" placeholder="Confirm new" autocomplete="new-password" minlength="8" required>
                            </div>
                            <div class="col-12 d-grid d-sm-block mt-2">
                                <button type="submit" class="btn btn-outline-primary" id="acct-pass-save">Update password</button>
                            </div>
                            <div class="col-12"><div id="acct-pass-msg" class="small mt-1"></div></div>
                        </form>
                    </div>
                </div>

                <!-- Portal Toggle -->
                ${isActive && hasActiveSub ? `
                <div class="dash-card mb-4">
                    <div class="dash-card-header">
                        <h6><i class="bi bi-globe me-2 text-success"></i>HOA Portal</h6>
                    </div>
                    <div class="dash-card-body">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                            <div>
                                <h6 class="mb-1">Portal Visibility</h6>
                                <p class="text-muted small mb-0">
                                    ${portalUrlHTML}
                                </p>
                                <p class="text-muted small mb-0 mt-1">
                                    When unpublished, visitors will see a maintenance page instead of your HOA portal.
                                </p>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <span id="portal-status-label" class="badge ${portalBadgeClass}">
                                    ${portalLabel}
                                </span>
                                <div class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" role="switch"
                                           id="portal-toggle" ${portalChecked}
                                           style="width:3rem;height:1.5rem;cursor:pointer">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>` : `
                <div class="dash-card mb-4">
                    <div class="dash-card-header">
                        <h6><i class="bi bi-globe me-2 text-muted"></i>HOA Portal</h6>
                    </div>
                    <div class="dash-card-body text-center py-4">
                        <i class="bi bi-globe fs-1 text-muted d-block mb-2"></i>
                        <p class="text-muted small mb-0">Portal management is available after subscribing to a plan. <a href="#billing" class="text-primary">View Plans</a></p>
                    </div>
                </div>`}

                <!-- Danger Zone -->
                ${isOwner ? `
                <div class="dash-card border-danger border-opacity-50">
                    <div class="dash-card-header" style="background:rgba(220,53,69,0.05)">
                        <h6 class="text-danger"><i class="bi bi-exclamation-triangle me-2"></i>Danger Zone</h6>
                    </div>
                    <div class="dash-card-body">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                            <div>
                                <h6 class="mb-1">Delete Account</h6>
                                <p class="text-muted small mb-0">
                                    Permanently delete your HOA account, database, and all associated data.
                                    <strong>This action cannot be undone.</strong>
                                </p>
                                ${deleteSubWarning}
                            </div>
                            <button class="btn btn-outline-danger ${deleteDisabledClass}"
                                    id="delete-account-btn" ${deleteDisabledClass}>
                                <i class="bi bi-trash3 me-1"></i>Delete Account
                            </button>
                        </div>
                    </div>
                </div>` : `
                <div class="dash-card border-secondary border-opacity-25">
                    <div class="dash-card-header">
                        <h6 class="text-muted"><i class="bi bi-info-circle me-2"></i>Account Deletion</h6>
                    </div>
                    <div class="dash-card-body">
                        <p class="text-muted small mb-0">Only the account owner can delete the account.</p>
                    </div>
                </div>`}
            </div>
        </div>

        <!-- Delete Account Confirmation Modal -->
        <div class="modal fade" id="deleteAccountModal" tabindex="-1" data-bs-backdrop="static">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header border-0 pb-0">
                        <h5 class="modal-title text-danger fw-bold">
                            <i class="bi bi-exclamation-triangle me-2"></i>Delete Account
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-danger border-0">
                            <strong>This will permanently delete:</strong>
                            <ul class="mb-0 mt-2">
                                <li>Your HOA database and all its data</li>
                                <li>All properties, owners, billing records</li>
                                <li>All uploaded files and documents</li>
                                <li>Your SaaS account and payment history</li>
                            </ul>
                        </div>
                        <p class="fw-medium mb-2">Enter your password to confirm:</p>
                        <input type="password" class="form-control" id="delete-confirm-password"
                               placeholder="Your current password" autocomplete="current-password">
                        <div id="delete-error" class="text-danger small mt-2 d-none"></div>
                    </div>
                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-danger" id="confirm-delete-btn">
                            <i class="bi bi-trash3 me-1"></i>Permanently Delete
                        </button>
                    </div>
                </div>
            </div>
        </div>`;

        bindLogout();
        bindAccountEvents();
    }

    function bindAccountEvents() {
        const setMsg = (id, text, ok) => {
            const m = document.getElementById(id);
            if (m) { m.textContent = text; m.className = 'small mt-1 ' + (ok ? 'text-success' : 'text-danger'); }
        };
        const busy = (btn, on, label) => {
            if (!btn) return;
            btn.disabled = on;
            if (on) { btn.dataset.label = btn.textContent; btn.textContent = 'Please wait…'; }
            else { btn.textContent = label || btn.dataset.label || 'Save'; }
        };

        // Update profile (name)
        const profileForm = document.getElementById('acct-profile-form');
        if (profileForm) {
            profileForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const name = /** @type {HTMLInputElement} */ (document.getElementById('acct-fullname')).value.trim();
                const btn = document.getElementById('acct-profile-save');
                setMsg('acct-profile-msg', '', true);
                busy(btn, true);
                const res = await apiUpdateProfile(name);
                busy(btn, false, 'Save name');
                if (res?.status === 'success') {
                    state.user.full_name = res.data?.full_name || name;
                    setMsg('acct-profile-msg', 'Name updated.', true);
                    const navName = document.querySelector('.dash-nav-user');
                    if (navName) navName.textContent = state.user.full_name;
                } else {
                    setMsg('acct-profile-msg', res?.message || 'Could not update your name.', false);
                }
            });
        }

        // Change email (request confirmation)
        const emailForm = document.getElementById('acct-email-form');
        if (emailForm) {
            emailForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const email = /** @type {HTMLInputElement} */ (document.getElementById('acct-newemail')).value.trim();
                const pass = /** @type {HTMLInputElement} */ (document.getElementById('acct-email-pass')).value;
                const btn = document.getElementById('acct-email-save');
                setMsg('acct-email-msg', '', true);
                busy(btn, true);
                const res = await apiRequestEmailChange(email, pass);
                busy(btn, false, 'Update');
                if (res?.status === 'success') {
                    setMsg('acct-email-msg', res.message || 'Confirmation link sent to the new address.', true);
                    /** @type {HTMLInputElement} */ (document.getElementById('acct-email-pass')).value = '';
                } else {
                    setMsg('acct-email-msg', res?.message || 'Could not start the email change.', false);
                }
            });
        }

        // Change password
        const passwordForm = document.getElementById('acct-password-form');
        if (passwordForm) {
            passwordForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const cur = /** @type {HTMLInputElement} */ (document.getElementById('acct-curpass')).value;
                const nw = /** @type {HTMLInputElement} */ (document.getElementById('acct-newpass')).value;
                const cf = /** @type {HTMLInputElement} */ (document.getElementById('acct-confpass')).value;
                const btn = document.getElementById('acct-pass-save');
                setMsg('acct-pass-msg', '', true);
                if (nw !== cf) { setMsg('acct-pass-msg', 'New password and confirmation do not match.', false); return; }
                busy(btn, true);
                const res = await apiChangePassword(cur, nw, cf);
                busy(btn, false, 'Update password');
                if (res?.status === 'success') {
                    setMsg('acct-pass-msg', 'Password updated.', true);
                    passwordForm.reset();
                } else {
                    setMsg('acct-pass-msg', res?.message || 'Could not update your password.', false);
                }
            });
        }

        // Portal toggle
        const portalToggle = /** @type {HTMLInputElement} */ (document.getElementById('portal-toggle'));
        if (portalToggle) {
            portalToggle.addEventListener('change', async (e) => {
                const newValue = /** @type {HTMLInputElement} */ (e.target).checked;
                const label = document.getElementById('portal-status-label');
                portalToggle.disabled = true;

                const res = await apiTogglePortal(newValue);
                portalToggle.disabled = false;

                if (res?.status === 'success') {
                    if (label) {
                        label.textContent = newValue ? 'Published' : 'Unpublished';
                        label.className = 'badge ' + (newValue ? 'bg-success' : 'bg-secondary');
                    }
                    if (state.dashboardData) {
                        state.dashboardData.portal_enabled = newValue;
                    }
                    showToast(res.message || (newValue ? 'Portal published.' : 'Portal unpublished.'), 'success');
                } else {
                    // Revert toggle on failure
                    portalToggle.checked = !newValue;
                    showToast(res?.message || 'Failed to update portal status.', 'danger');
                }
            });
        }

        // Delete account button → open modal
        const deleteBtn = /** @type {HTMLButtonElement} */ (document.getElementById('delete-account-btn'));
        if (deleteBtn && !deleteBtn.disabled) {
            deleteBtn.addEventListener('click', () => {
                const modal = new bootstrap.Modal(document.getElementById('deleteAccountModal'));
                inputEl('delete-confirm-password').value = '';
                document.getElementById('delete-error').classList.add('d-none');
                modal.show();
            });
        }

        // Confirm delete
        const confirmBtn = /** @type {HTMLButtonElement} */ (document.getElementById('confirm-delete-btn'));
        if (confirmBtn) {
            confirmBtn.addEventListener('click', async () => {
                const passwordInput = inputEl('delete-confirm-password');
                const errorEl = document.getElementById('delete-error');
                const password = passwordInput?.value?.trim() || '';

                if (!password) {
                    errorEl.textContent = 'Please enter your password.';
                    errorEl.classList.remove('d-none');
                    return;
                }

                confirmBtn.disabled = true;
                confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Deleting…';
                errorEl.classList.add('d-none');

                const res = await apiDeleteAccount(password);

                if (res?.status === 'success') {
                    // Account deleted — redirect to login with message
                    state.user = null;
                    state.tenant = null;
                    state.csrfToken = null;
                    state.dashboardData = null;
                    state.subscription = null;
                    bootstrap.Modal.getInstance(document.getElementById('deleteAccountModal'))?.hide();
                    navigate('login');
                    showToast('Your account has been permanently deleted.', 'success');
                } else {
                    confirmBtn.disabled = false;
                    confirmBtn.innerHTML = '<i class="bi bi-trash3 me-1"></i>Permanently Delete';
                    errorEl.textContent = res?.message || 'Failed to delete account.';
                    errorEl.classList.remove('d-none');
                }
            });
        }
    }

    // ─── Public API ──────────────────────────────────────────────────────────
    return { init, navigate, sanitizeHTML, showToast, state };
})();

document.addEventListener('DOMContentLoaded', () => SaasApp.init());
