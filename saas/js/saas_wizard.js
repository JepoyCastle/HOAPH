/**
 * saas_wizard.js — Setup Wizard for SaaS Dashboard
 *
 * Runs the 7-step HOA setup wizard from the SaaS dashboard (hoaph.site)
 * instead of inside the tenant app. Saves settings to the tenant DB remotely
 * via the SaaS API (save_wizard, complete_wizard, get_wizard endpoints).
 *
 * 7-step guided wizard:
 *   1. Welcome & HOA Identity
 *   2. Monthly Dues & Billing
 *   3. Penalties & Late Fees
 *   4. Payment Reminders
 *   5. Email / SMTP Setup
 *   6. Modules & Features
 *   7. Review & Launch
 */

const SaasWizard = (() => {
    'use strict';

    // ── State ──────────────────────────────────────────────────────────────
    const wiz = {
        currentStep: 1,
        totalSteps: 7,
        settings: {},
        saving: false,
        loaded: false,
    };

    // ── Step Definitions ───────────────────────────────────────────────────
    const WIZARD_STEPS = [
        { num: 1, key: 'identity',   icon: 'bi-building',       title: 'HOA Identity',       desc: 'Tell us about your HOA' },
        { num: 2, key: 'billing',    icon: 'bi-receipt',         title: 'Monthly Dues',       desc: 'How you charge homeowners' },
        { num: 3, key: 'penalties',  icon: 'bi-exclamation-triangle', title: 'Penalties & Fees', desc: 'Late payment policies' },
        { num: 4, key: 'reminders',  icon: 'bi-bell',           title: 'Payment Reminders',  desc: 'Automated notices' },
        { num: 5, key: 'email',      icon: 'bi-envelope-at',    title: 'Email Setup',        desc: 'Configure your outgoing email' },
        { num: 6, key: 'modules',    icon: 'bi-grid-3x3-gap',   title: 'Features',           desc: 'Choose what to enable' },
        { num: 7, key: 'review',     icon: 'bi-rocket-takeoff', title: 'Review & Launch',    desc: 'Confirm and go live' },
    ];

    const SMTP_PRESETS = {
        gmail:    { host: 'smtp.gmail.com',        port: 587, secure: 'tls', note: 'Use an <a href="https://myaccount.google.com/apppasswords" target="_blank">App Password</a> — not your regular password.' },
        outlook:  { host: 'smtp-mail.outlook.com', port: 587, secure: 'tls', note: 'Use your Outlook/Hotmail password or app password.' },
        yahoo:    { host: 'smtp.mail.yahoo.com',   port: 587, secure: 'tls', note: 'Generate an app password from Yahoo account settings.' },
        zoho:     { host: 'smtp.zoho.com',         port: 587, secure: 'tls', note: 'Use your Zoho Mail credentials.' },
        custom:   { host: '',                      port: 587, secure: 'tls', note: 'Enter your SMTP server details manually.' },
    };

    // ── Helpers ────────────────────────────────────────────────────────────
    function esc(str) {
        if (str == null) return '';
        return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#x27;');
    }

    let _apiCallFn = null;
    let _showToastFn = null;
    let _navigateFn = null;
    let _csrfFn = null;

    function init(apiCall, showToast, navigateFn, getCsrf) {
        _apiCallFn = apiCall;
        _showToastFn = showToast;
        _navigateFn = navigateFn;
        _csrfFn = getCsrf;
    }

    async function api(action, data = {}, method = 'POST') {
        if (method === 'POST' && _csrfFn) {
            data.csrf_token = _csrfFn();
        }
        return _apiCallFn(action, data, method);
    }

    function toast(msg, type) { if (_showToastFn) _showToastFn(msg, type); }

    // ── Main Render ────────────────────────────────────────────────────────
    async function render(container) {
        if (!wiz.loaded) {
            container.innerHTML = `<div class="d-flex align-items-center justify-content-center" style="min-height:60vh">
                <div class="text-center text-muted"><div class="spinner-border text-success mb-3"></div><p>Loading setup wizard...</p></div></div>`;
            const res = await api('get_wizard', {}, 'GET');
            if (!res || res.status !== 'success') {
                container.innerHTML = '<div class="alert alert-danger m-4">Failed to load wizard data. Please try again.</div>';
                return;
            }
            wiz.settings = res.data.settings || {};
            wiz.currentStep = 1;
            wiz.loaded = true;

            // If wizard is already completed, redirect to dashboard
            if (res.data.completed) {
                toast('Setup wizard is already completed!', 'success');
                if (_navigateFn) _navigateFn('dashboard');
                return;
            }
        }

        const step = WIZARD_STEPS[wiz.currentStep - 1];

        container.innerHTML = `
        <div class="setup-wizard" style="max-width:820px;margin:0 auto;padding:24px 16px;">
            <!-- Header -->
            <div class="text-center mb-4">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success bg-opacity-10 mb-3" style="width:64px;height:64px;">
                    <i class="bi bi-gear-wide-connected text-success" style="font-size:1.8rem;"></i>
                </div>
                <h3 class="fw-bold mb-1">Set Up Your HOA System</h3>
                <p class="text-muted mb-0">Let's get everything configured so you can start managing your community.</p>
            </div>

            <!-- Step Progress -->
            <div class="wizard-stepper d-flex align-items-center justify-content-center gap-1 mb-4 flex-wrap" id="wizard-stepper">
                ${WIZARD_STEPS.map((s, i) => {
                    const st2 = s.num < wiz.currentStep ? 'completed' : s.num === wiz.currentStep ? 'active' : 'upcoming';
                    return `<div class="wizard-step-indicator d-flex align-items-center">
                        ${i > 0 ? `<div class="wizard-step-line ${st2 === 'upcoming' ? 'bg-secondary bg-opacity-25' : 'bg-success'}" style="width:24px;height:2px;"></div>` : ''}
                        <div class="wizard-step-dot d-flex align-items-center justify-content-center rounded-circle
                            ${st2 === 'completed' ? 'bg-success text-white' : st2 === 'active' ? 'border border-2 border-success text-success bg-white' : 'border border-secondary-subtle text-muted bg-light'}"
                            style="width:32px;height:32px;font-size:0.75rem;font-weight:600;cursor:${st2 !== 'upcoming' ? 'pointer' : 'default'};flex-shrink:0;"
                            data-step="${s.num}" title="${esc(s.title)}">
                            ${st2 === 'completed' ? '<i class="bi bi-check-lg"></i>' : s.num}
                        </div>
                    </div>`;
                }).join('')}
            </div>

            <!-- Step Title -->
            <div class="text-center mb-3">
                <span class="badge bg-success bg-opacity-10 text-success mb-2">Step ${wiz.currentStep} of ${wiz.totalSteps}</span>
                <h4 class="fw-semibold mb-1"><i class="bi ${step.icon} me-2"></i>${esc(step.title)}</h4>
                <p class="text-muted small mb-0">${esc(step.desc)}</p>
            </div>

            <!-- Step Content -->
            <div class="card shadow-sm border-0">
                <div class="card-body p-4" id="wizard-step-content"></div>
            </div>

            <!-- Navigation -->
            <div class="d-flex justify-content-between align-items-center mt-3" id="wizard-nav">
                <div>
                    ${wiz.currentStep > 1
                        ? '<button class="btn btn-outline-secondary" id="wizard-prev"><i class="bi bi-arrow-left me-1"></i>Back</button>'
                        : `<a href="#dashboard" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Dashboard</a>`}
                </div>
                <div class="d-flex gap-2">
                    ${wiz.currentStep < wiz.totalSteps
                        ? `${wiz.currentStep > 2 ? '<button class="btn btn-link text-muted btn-sm" id="wizard-skip-step">Skip this step</button>' : ''}
                           <button class="btn btn-success" id="wizard-next">Save & Continue <i class="bi bi-arrow-right ms-1"></i></button>`
                        : '<button class="btn btn-success btn-lg px-4" id="wizard-launch"><i class="bi bi-rocket-takeoff me-2"></i>Launch My HOA System</button>'}
                </div>
            </div>
        </div>`;

        renderStepContent();
        bindEvents(container);
    }

    // ── Render step content ────────────────────────────────────────────────
    function renderStepContent() {
        const el = document.getElementById('wizard-step-content');
        if (!el) return;
        switch (wiz.currentStep) {
            case 1: el.innerHTML = step1(); break;
            case 2: el.innerHTML = step2(); break;
            case 3: el.innerHTML = step3(); break;
            case 4: el.innerHTML = step4(); break;
            case 5: el.innerHTML = step5(); break;
            case 6: el.innerHTML = step6(); break;
            case 7: el.innerHTML = step7(); break;
        }
        bindStepEvents(wiz.currentStep);
    }

    // ── Step 1: HOA Identity ───────────────────────────────────────────────
    function step1() {
        const s = wiz.settings;
        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-lightbulb me-1"></i> Start with the basics — your HOA's name, address, and contact information. This appears on invoices, emails, and reports.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
        <div class="row g-3">
            <div class="col-12">
                <label class="form-label fw-semibold">HOA / Subdivision Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control form-control-lg" id="wiz-company-name" value="${esc(s.company_name || '')}"
                    placeholder="e.g. Greenfield Heights HOA" maxlength="200" required>
                <div class="form-text">The official name of your homeowners association.</div>
            </div>
            <div class="col-12">
                <label class="form-label fw-semibold">Complete Address</label>
                <textarea class="form-control" id="wiz-hoa-address" rows="2" maxlength="500"
                    placeholder="e.g. Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas">${esc(s.hoa_address || '')}</textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Contact Email <span class="text-danger">*</span></label>
                <input type="email" class="form-control" id="wiz-contact-email" value="${esc(s.hoa_contact_email || '')}"
                    placeholder="admin@yourhoa.com">
                <div class="form-text">Used as the reply-to address for system emails.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Contact Phone</label>
                <input type="tel" class="form-control" id="wiz-contact-phone" value="${esc(s.hoa_contact_phone || '')}"
                    placeholder="(043) 555-1234" maxlength="50">
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">TIN (Tax ID)</label>
                <input type="text" class="form-control" id="wiz-tin" value="${esc(s.tin_id || '')}"
                    placeholder="000-000-000-000" maxlength="50">
                <div class="form-text">Appears on official receipts and financial documents.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">DHSUD Registration Number</label>
                <input type="text" class="form-control" id="wiz-dhsud" value="${esc(s.dhsud_registration_number || '')}"
                    placeholder="e.g. DHSUD-IV-0001-2024" maxlength="100">
                <div class="form-text">Your HOA's DHSUD registration per RA 9904. Optional but recommended.</div>
            </div>
        </div>`;
    }

    // ── Step 2: Monthly Dues & Billing ─────────────────────────────────────
    function step2() {
        const s = wiz.settings;
        const mode = s.dues_billing_mode || 'per_sqm';
        const perSqm = s.pesos_per_sqm || '8.00';
        const flatRate = s.flat_rate_amount || '0.00';
        const cutoff = s.soa_cutoff_day || '17';
        const genMode = s.esoa_generation_mode || 'generate_only';
        const now = new Date();
        const billingStartMonth = Number.parseInt(s.hoa_billing_start_month || (now.getMonth() + 1));
        const billingStartYear  = Number.parseInt(s.hoa_billing_start_year  || now.getFullYear());
        const delinqThreshold   = Number.parseInt(s.delinquency_unpaid_months_threshold || '4');
        const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];

        return `
        <div class="alert alert-warning alert-dismissible fade show small" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            <strong>Set your HOA billing start date first — before adding properties.</strong>
            Monthly dues will never be generated earlier than this date.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div class="card border-success mb-4">
            <div class="card-header bg-success bg-opacity-10 d-flex align-items-center gap-2 py-2">
                <i class="bi bi-calendar-check text-success"></i>
                <span class="fw-semibold">HOA Billing Establishment Date</span>
                <span class="badge bg-danger ms-auto" style="font-size:0.7rem">Required</span>
            </div>
            <div class="card-body">
                <p class="small text-muted mb-3">
                    This is the month and year your HOA officially started charging dues.
                    Per <strong>RA 9904</strong>, dues must only be charged from the formally established date.
                </p>
                <div class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label fw-semibold">Starting Month</label>
                        <select class="form-select" id="wiz-hoa-start-month">
                            ${months.map((m, i) => `<option value="${i+1}" ${billingStartMonth === i+1 ? 'selected' : ''}>${m}</option>`).join('')}
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold">Year</label>
                        <input type="number" class="form-control" id="wiz-hoa-start-year" value="${billingStartYear}" min="2000" max="2100">
                    </div>
                </div>
            </div>
        </div>

        <h6 class="fw-semibold mb-3"><i class="bi bi-calculator me-2 text-success"></i>How are monthly dues calculated?</h6>
        <div class="row g-3 mb-4">
            <div class="col-12">
                <div class="d-flex gap-3 flex-wrap">
                    <div class="form-check form-check-inline p-0">
                        <div class="card cursor-pointer border-2 ${mode === 'per_sqm' ? 'border-success' : ''}" style="min-width:220px;">
                            <label class="card-body d-flex align-items-start gap-3 mb-0 cursor-pointer" for="wiz-mode-sqm">
                                <input class="form-check-input mt-1" type="radio" name="wiz-billing-mode" id="wiz-mode-sqm" value="per_sqm" ${mode === 'per_sqm' ? 'checked' : ''}>
                                <div>
                                    <strong>Per Square Meter</strong>
                                    <p class="text-muted small mb-0">Dues = lot area &times; rate per sqm.</p>
                                </div>
                            </label>
                        </div>
                    </div>
                    <div class="form-check form-check-inline p-0">
                        <div class="card cursor-pointer border-2 ${mode === 'flat_rate' ? 'border-success' : ''}" style="min-width:220px;">
                            <label class="card-body d-flex align-items-start gap-3 mb-0 cursor-pointer" for="wiz-mode-flat">
                                <input class="form-check-input mt-1" type="radio" name="wiz-billing-mode" id="wiz-mode-flat" value="flat_rate" ${mode === 'flat_rate' ? 'checked' : ''}>
                                <div>
                                    <strong>Flat Rate</strong>
                                    <p class="text-muted small mb-0">Everyone pays the same fixed amount.</p>
                                </div>
                            </label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-6" id="wiz-sqm-rate-group" style="${mode === 'per_sqm' ? '' : 'display:none'}">
                <label class="form-label fw-semibold">Rate per Square Meter (&#8369;)</label>
                <div class="input-group">
                    <span class="input-group-text">&#8369;</span>
                    <input type="number" class="form-control" id="wiz-per-sqm" value="${esc(perSqm)}" min="0" step="0.01">
                </div>
                <div class="form-text">Example: &#8369;8/sqm &times; 100sqm = &#8369;800/month</div>
            </div>
            <div class="col-md-6" id="wiz-flat-rate-group" style="${mode === 'flat_rate' ? '' : 'display:none'}">
                <label class="form-label fw-semibold">Monthly Amount (&#8369;)</label>
                <div class="input-group">
                    <span class="input-group-text">&#8369;</span>
                    <input type="number" class="form-control" id="wiz-flat-rate" value="${esc(flatRate)}" min="0" step="0.01">
                </div>
            </div>
        </div>

        <hr>
        <h6 class="fw-semibold mb-3"><i class="bi bi-calendar-event me-2 text-success"></i>Billing Cutoff & Generation</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fw-semibold">Billing Cutoff Day</label>
                <select class="form-select" id="wiz-cutoff-day">
                    ${Array.from({length: 28}, (_, i) => i + 1).map(d =>
                        `<option value="${d}" ${Number.parseInt(cutoff) === d ? 'selected' : ''}>${d}${d === 1 ? 'st' : d === 2 ? 'nd' : d === 3 ? 'rd' : 'th'} of the month</option>`
                    ).join('')}
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">SOA Generation Mode</label>
                <select class="form-select" id="wiz-gen-mode">
                    <option value="automatic" ${genMode === 'automatic' ? 'selected' : ''}>Automatic — generate &amp; email SOAs</option>
                    <option value="generate_only" ${genMode === 'generate_only' ? 'selected' : ''}>Generate Only — create but don't email</option>
                    <option value="manual" ${genMode === 'manual' ? 'selected' : ''}>Manual — I'll generate them myself</option>
                </select>
            </div>
        </div>

        <hr>
        <h6 class="fw-semibold mb-3"><i class="bi bi-shield-exclamation me-2 text-danger"></i>Delinquency Policy</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fw-semibold">Delinquency Threshold (Unpaid Months)</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="wiz-delinq-threshold" value="${delinqThreshold}" min="1" max="24">
                    <span class="input-group-text">months</span>
                </div>
                <div class="form-text">Homeowners are flagged delinquent after this many unpaid months.</div>
            </div>
        </div>`;
    }

    // ── Step 3: Penalties & Late Fees ──────────────────────────────────────
    function step3() {
        const s = wiz.settings;
        const enabled = s.penalty_enabled === '1';
        const type = s.penalty_type || 'percentage';
        const rate = s.penalty_rate || '2.00';
        const grace = s.penalty_grace_days || '30';
        const cap = s.penalty_cap_pct || '0';
        const autoLate = s.auto_calculate_late_fees !== '0';
        const latePct = s.late_fee_percentage || '5';
        const lateCap = s.late_fee_cap_days || '90';

        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-lightbulb me-1"></i> Decide if and how your HOA penalizes late payments. Many HOAs start with penalties disabled.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div class="mb-4">
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="wiz-penalty-enabled" ${enabled ? 'checked' : ''}>
                <label class="form-check-label fw-semibold" for="wiz-penalty-enabled">Enable Penalty System</label>
            </div>
        </div>

        <div id="wiz-penalty-details" style="${enabled ? '' : 'display:none'}">
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Penalty Type</label>
                    <select class="form-select" id="wiz-penalty-type">
                        <option value="percentage" ${type === 'percentage' ? 'selected' : ''}>Percentage of balance</option>
                        <option value="fixed" ${type === 'fixed' ? 'selected' : ''}>Fixed amount</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Penalty Rate</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="wiz-penalty-rate" value="${esc(rate)}" min="0" max="100" step="0.01">
                        <span class="input-group-text" id="wiz-penalty-suffix">${type === 'percentage' ? '%' : '&#8369;'}</span>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Grace Period (days)</label>
                    <input type="number" class="form-control" id="wiz-grace-days" value="${esc(grace)}" min="0" max="365">
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Penalty Cap (%)</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="wiz-penalty-cap" value="${esc(cap)}" min="0" max="100" step="0.01">
                        <span class="input-group-text">%</span>
                    </div>
                    <div class="form-text">Maximum penalty as % of original amount. 0 = no cap.</div>
                </div>
            </div>

            <hr>
            <h6 class="fw-semibold mb-3">Late Fee Settings</h6>
            <div class="row g-3">
                <div class="col-12">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="wiz-auto-late" ${autoLate ? 'checked' : ''}>
                        <label class="form-check-label fw-semibold" for="wiz-auto-late">Auto-calculate Late Fees</label>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Late Fee Percentage</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="wiz-late-pct" value="${esc(latePct)}" min="0" max="100" step="0.01">
                        <span class="input-group-text">%</span>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Late Fee Cap (days)</label>
                    <input type="number" class="form-control" id="wiz-late-cap" value="${esc(lateCap)}" min="0" max="365">
                </div>
            </div>
        </div>`;
    }

    // ── Step 4: Payment Reminders ──────────────────────────────────────────
    function step4() {
        const s = wiz.settings;
        const enabled = s.overdue_reminder_enabled === '1';
        const day = s.overdue_reminder_day || '14';
        const freq = s.overdue_reminder_frequency || 'monthly';
        const collection = s.enable_collection_tracking !== '0';

        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-lightbulb me-1"></i> Automated reminders help reduce delinquencies. Homeowners receive email notices when payments are overdue.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div class="mb-4">
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="wiz-reminder-enabled" ${enabled ? 'checked' : ''}>
                <label class="form-check-label fw-semibold" for="wiz-reminder-enabled">Enable Overdue Payment Reminders</label>
            </div>
        </div>

        <div id="wiz-reminder-details" style="${enabled ? '' : 'display:none'}">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Send Reminder On</label>
                    <select class="form-select" id="wiz-reminder-day">
                        ${Array.from({length: 28}, (_, i) => i + 1).map(d =>
                            `<option value="${d}" ${Number.parseInt(day) === d ? 'selected' : ''}>${d}${d === 1 ? 'st' : d === 2 ? 'nd' : d === 3 ? 'rd' : 'th'} of each month</option>`
                        ).join('')}
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold">Reminder Frequency</label>
                    <select class="form-select" id="wiz-reminder-freq">
                        <option value="weekly" ${freq === 'weekly' ? 'selected' : ''}>Weekly</option>
                        <option value="biweekly" ${freq === 'biweekly' ? 'selected' : ''}>Every 2 Weeks</option>
                        <option value="monthly" ${freq === 'monthly' ? 'selected' : ''}>Monthly (recommended)</option>
                    </select>
                </div>
            </div>
        </div>

        <hr class="my-4">
        <h6 class="fw-semibold mb-3"><i class="bi bi-clipboard-check me-2 text-success"></i>Collection Tracking</h6>
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="wiz-collection-tracking" ${collection ? 'checked' : ''}>
            <label class="form-check-label fw-semibold" for="wiz-collection-tracking">Enable Collection Tracking</label>
        </div>
        <div class="form-text">Track which delinquent accounts have been contacted.</div>`;
    }

    // ── Step 5: Email / SMTP Setup ─────────────────────────────────────────
    function step5() {
        const s = wiz.settings;
        const host = esc(s.smtp_host || '');
        const port = s.smtp_port || '587';
        const secure = s.smtp_secure || 'tls';
        const user = esc(s.smtp_user || '');
        const isPlaceholder = !host || host === 'smtp.example.com';
        const hasPass = s.smtp_pass && s.smtp_pass !== 'demo_placeholder' && s.smtp_pass !== '';

        let detectedProvider = 'custom';
        if (host.includes('gmail')) detectedProvider = 'gmail';
        else if (host.includes('outlook') || host.includes('hotmail')) detectedProvider = 'outlook';
        else if (host.includes('yahoo')) detectedProvider = 'yahoo';
        else if (host.includes('zoho')) detectedProvider = 'zoho';

        return `
        <div class="alert alert-warning alert-dismissible fade show small" role="alert">
            <i class="bi bi-info-circle me-1"></i> <strong>Email is required</strong> for sending SOA statements, payment reminders, and password resets.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <h6 class="fw-semibold mb-3">Quick Setup — Choose Your Email Provider</h6>
        <div class="d-flex gap-2 flex-wrap mb-3">
            ${Object.entries(SMTP_PRESETS).map(([key]) => `
                <button class="btn btn-sm ${detectedProvider === key ? 'btn-success' : 'btn-outline-secondary'} wiz-smtp-preset" data-provider="${key}">
                    ${key === 'gmail' ? '<i class="bi bi-google me-1"></i>Gmail' :
                      key === 'outlook' ? '<i class="bi bi-microsoft me-1"></i>Outlook' :
                      key === 'yahoo' ? '<i class="bi bi-envelope me-1"></i>Yahoo' :
                      key === 'zoho' ? '<i class="bi bi-envelope-at me-1"></i>Zoho' :
                      '<i class="bi bi-gear me-1"></i>Custom'}
                </button>`).join('')}
        </div>
        <div id="wiz-smtp-provider-note" class="alert alert-light small mb-3" style="${detectedProvider !== 'custom' ? '' : 'display:none'}">
            ${SMTP_PRESETS[detectedProvider]?.note || ''}
        </div>

        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fw-semibold">SMTP Host</label>
                <input type="text" class="form-control" id="wiz-smtp-host" value="${isPlaceholder ? '' : host}" placeholder="smtp.gmail.com">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold">Port</label>
                <input type="number" class="form-control" id="wiz-smtp-port" value="${port}" min="1" max="65535">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold">Security</label>
                <select class="form-select" id="wiz-smtp-secure">
                    <option value="tls" ${secure === 'tls' ? 'selected' : ''}>TLS (recommended)</option>
                    <option value="ssl" ${secure === 'ssl' ? 'selected' : ''}>SSL</option>
                    <option value="none" ${secure === 'none' ? 'selected' : ''}>None</option>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Email / Username</label>
                <input type="email" class="form-control" id="wiz-smtp-user" value="${user === 'greenfieldhoa@example.com' ? '' : user}" placeholder="yourhoa@gmail.com">
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Password / App Password</label>
                <div class="input-group">
                    <input type="password" class="form-control" id="wiz-smtp-pass" value="" placeholder="${hasPass ? '(saved — enter new to change)' : 'Enter your email password'}">
                    <button class="btn btn-outline-secondary" type="button" id="wiz-smtp-toggle-pass" title="Show/hide">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <div class="form-text">For Gmail: use an <strong>App Password</strong>, not your regular password.</div>
            </div>
        </div>`;
    }

    // ── Step 6: Modules & Features ─────────────────────────────────────────
    function step6() {
        const s = wiz.settings;

        const modules = [
            { key: 'module_properties_enabled', icon: 'bi-houses', label: 'Properties & Owners', desc: 'Manage lots, blocks, owners', default: true, required: true, group: 'Core' },
            { key: 'module_payments_enabled',       icon: 'bi-credit-card',            label: 'Payments',       desc: 'Record and manage HOA payments',     default: true, group: 'Financials' },
            { key: 'module_payment_proofs_enabled', icon: 'bi-camera',                 label: 'Payment Proofs', desc: 'Upload proof-of-payment images',     default: true, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },
            { key: 'module_expenses_enabled',       icon: 'bi-wallet2',                label: 'Expenses',       desc: 'Track HOA expenses',                 default: true, group: 'Financials' },
            { key: 'module_budget_enabled',         icon: 'bi-clipboard-data',         label: 'Budget',         desc: 'Plan and track budgets',             default: true, group: 'Financials' },
            { key: 'module_refunds_enabled',        icon: 'bi-arrow-counterclockwise', label: 'Bond Refunds',   desc: 'Process construction bond refunds',  default: false, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },
            { key: 'module_invoices_enabled',       icon: 'bi-receipt',                label: 'Invoices',       desc: 'Create and send invoices',           default: true, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },
            { key: 'module_chart_of_accounts_enabled',  icon: 'bi-journal-text',         label: 'Chart of Accounts',  desc: 'Double-entry accounting',          default: true, group: 'Accounting' },
            { key: 'module_journal_entries_enabled',     icon: 'bi-pencil-square',        label: 'Journal Entries',    desc: 'Manual accounting entries',        default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
            { key: 'module_fund_transfers_enabled',      icon: 'bi-arrow-left-right',     label: 'Fund Transfers',     desc: 'Transfer funds between accounts',  default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
            { key: 'module_transaction_history_enabled', icon: 'bi-list-columns-reverse', label: 'General Ledger',     desc: 'View all transactions',            default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
            { key: 'module_financial_reports_enabled',   icon: 'bi-bar-chart-line',       label: 'Financial Reports',  desc: 'Balance sheet, P&L, cash flow',    default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
            { key: 'module_announcements_enabled',         icon: 'bi-megaphone',           label: 'Announcements',        desc: 'Post community announcements',      default: true, group: 'Community' },
            { key: 'module_events_enabled',                icon: 'bi-calendar-event',      label: 'Events',               desc: 'Community events calendar',         default: true, group: 'Community' },
            { key: 'module_violations_enabled',            icon: 'bi-exclamation-octagon', label: 'Violations & Fines',   desc: 'Track rule violations',             default: true, group: 'Community' },
            { key: 'module_stickers_enabled',              icon: 'bi-car-front',           label: 'Car Stickers',         desc: 'Vehicle registration management',   default: true, group: 'Community' },
            { key: 'module_concerns_enabled',              icon: 'bi-chat-dots',           label: 'Concerns / Tickets',   desc: 'Resident complaints tracking',      default: true, group: 'Community' },
            { key: 'module_communications_enabled',        icon: 'bi-envelope-paper',      label: 'Communications',       desc: 'Email templates, bulk messaging',   default: true, group: 'Community' },
            { key: 'module_construction_permits_enabled',  icon: 'bi-tools',               label: 'Construction Permits', desc: 'Construction bond approvals',       default: false, group: 'Community' },
            { key: 'module_property_transfer_enabled',     icon: 'bi-arrow-left-right',    label: 'Property Transfer',    desc: 'Transfer ownership',                default: false, group: 'Community' },
            { key: 'module_inventory_enabled',   icon: 'bi-box-seam',       label: 'Inventory',            desc: 'Track HOA equipment and supplies',  default: false, group: 'Assets & Facilities' },
            { key: 'module_rentals_enabled',     icon: 'bi-tag',            label: 'Equipment Rentals',    desc: 'Rent equipment to homeowners',      default: false, group: 'Assets & Facilities', requires: 'module_inventory_enabled', requiresLabel: 'Inventory' },
            { key: 'module_bookings_enabled',    icon: 'bi-calendar-check', label: 'Facility Booking',     desc: 'Reserve clubhouses, pools, courts', default: true,  group: 'Assets & Facilities' },
            { key: 'module_maintenance_enabled', icon: 'bi-wrench',         label: 'Maintenance Requests', desc: 'Track maintenance work orders',     default: true,  group: 'Assets & Facilities' },
        ];

        const features = [
            { key: 'enable_membership_fee',  icon: 'bi-person-badge',      label: 'Membership Fee',  desc: 'Charge a one-time membership fee per owner', default: true },
            { key: 'enable_fine_management', icon: 'bi-currency-exchange', label: 'Fine Management', desc: 'Manage violation fines and payments',        default: true },
            { key: 'enable_tenant_tracking', icon: 'bi-people',            label: 'Tenant Tracking', desc: 'Track renters and non-owner occupants',      default: true },
        ];

        const groupIcons = { 'Core': 'bi-shield-check', 'Financials': 'bi-cash-stack', 'Accounting': 'bi-calculator', 'Community': 'bi-people', 'Assets & Facilities': 'bi-building-gear' };

        const grouped = {};
        modules.forEach(m => { (grouped[m.group] = grouped[m.group] || []).push(m); });

        const groupsHtml = Object.entries(grouped).map(([group, mods]) => {
            const modsHtml = mods.map(m => {
                const checked = s[m.key] !== undefined ? s[m.key] === '1' : m.default;
                const parentChecked = m.requires ? (s[m.requires] !== undefined ? s[m.requires] === '1' : (modules.find(p => p.key === m.requires)?.default ?? true)) : true;
                const effectiveChecked = checked && parentChecked;
                const isLocked = m.required || (!parentChecked && m.requires);

                let badge = '';
                if (m.required) badge = ' <span class="badge bg-success-subtle text-success">Required</span>';
                else if (m.requires && !parentChecked) badge = ` <span class="text-danger" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> Enable <strong>${esc(m.requiresLabel)}</strong> first</span>`;
                else if (m.requires) badge = ` <span class="text-muted" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> ${esc(m.requiresLabel)}</span>`;

                return `
                <div class="col-md-6">
                    <div class="card h-100 ${effectiveChecked ? 'border-success' : ''} ${m.required ? 'bg-success bg-opacity-10' : ''} ${isLocked && !m.required ? 'opacity-50' : ''}">
                        <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input wiz-module-toggle" type="checkbox" id="wiz-${m.key}"
                                    data-key="${m.key}" data-requires="${m.requires || ''}" ${effectiveChecked ? 'checked' : ''} ${isLocked ? 'disabled' : ''}>
                            </div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold small"><i class="bi ${m.icon} me-1 text-success"></i>${esc(m.label)}${badge}</div>
                                <div class="text-muted" style="font-size:0.75rem;">${esc(m.desc)}</div>
                            </div>
                        </div>
                    </div>
                </div>`;
            }).join('');
            return `<h6 class="fw-semibold mb-2 mt-3"><i class="bi ${groupIcons[group] || 'bi-folder'} me-2 text-success"></i>${group}</h6><div class="row g-2 mb-2">${modsHtml}</div>`;
        }).join('');

        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-lightbulb me-1"></i> Enable only the modules you need now. You can turn others on anytime later.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
        <h5 class="fw-bold mb-0"><i class="bi bi-grid-3x3 me-2 text-success"></i>System Modules</h5>
        ${groupsHtml}
        <hr class="my-3">
        <h5 class="fw-bold mb-3"><i class="bi bi-toggles me-2 text-success"></i>Feature Flags</h5>
        <div class="row g-2">
            ${features.map(f => {
                const checked = s[f.key] !== undefined ? s[f.key] === '1' : f.default;
                return `
                <div class="col-md-6">
                    <div class="card h-100 ${checked ? 'border-success' : ''}">
                        <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input wiz-feature-toggle" type="checkbox" id="wiz-${f.key}" data-key="${f.key}" ${checked ? 'checked' : ''}>
                            </div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold small"><i class="bi ${f.icon} me-1 text-success"></i>${esc(f.label)}</div>
                                <div class="text-muted" style="font-size:0.75rem;">${esc(f.desc)}</div>
                            </div>
                        </div>
                    </div>
                </div>`;
            }).join('')}
        </div>
        <div class="text-end mt-3">
            <button class="btn btn-sm btn-outline-success me-1" id="wiz-enable-all">Enable All</button>
            <button class="btn btn-sm btn-outline-secondary" id="wiz-disable-all">Disable Optional</button>
        </div>`;
    }

    // ── Step 7: Review & Launch ────────────────────────────────────────────
    function step7() {
        const s = wiz.settings;
        const mode = s.dues_billing_mode || 'per_sqm';
        const penaltyEnabled = s.penalty_enabled === '1';
        const reminderEnabled = s.overdue_reminder_enabled === '1';
        const smtpConfigured = s.smtp_host && s.smtp_host !== 'smtp.example.com' && s.smtp_host !== '';
        const moduleKeys = Object.keys(s).filter(k => k.startsWith('module_') && k.endsWith('_enabled'));
        const enabledModules = moduleKeys.filter(k => s[k] === '1').length;

        return `
        <div class="text-center mb-4">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success bg-opacity-10 mb-2" style="width:56px;height:56px;">
                <i class="bi bi-check-circle text-success" style="font-size:1.5rem;"></i>
            </div>
            <h5 class="fw-bold">You're Almost Ready!</h5>
            <p class="text-muted">Review your configuration below. You can change any of these later in Settings.</p>
        </div>

        <div class="row g-3">
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-building me-1"></i>HOA Identity</h6>
                        <table class="table table-sm table-borderless mb-0 small">
                            <tr><td class="text-muted" style="width:40%">Name</td><td class="fw-medium">${esc(s.company_name || '—')}</td></tr>
                            <tr><td class="text-muted">Email</td><td>${esc(s.hoa_contact_email || '—')}</td></tr>
                            <tr><td class="text-muted">Phone</td><td>${esc(s.hoa_contact_phone || '—')}</td></tr>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-receipt me-1"></i>Billing</h6>
                        <table class="table table-sm table-borderless mb-0 small">
                            <tr><td class="text-muted" style="width:40%">Mode</td><td class="fw-medium">${mode === 'per_sqm' ? 'Per Square Meter' : 'Flat Rate'}</td></tr>
                            <tr><td class="text-muted">Rate</td><td>${mode === 'per_sqm' ? '&#8369;' + esc(s.pesos_per_sqm || '8.00') + '/sqm' : '&#8369;' + esc(s.flat_rate_amount || '0.00') + '/month'}</td></tr>
                            <tr><td class="text-muted">Cutoff</td><td>${esc(s.soa_cutoff_day || '17')}th of the month</td></tr>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-exclamation-triangle me-1"></i>Penalties</h6>
                        ${penaltyEnabled
                            ? `<table class="table table-sm table-borderless mb-0 small">
                                <tr><td class="text-muted" style="width:40%">Status</td><td><span class="badge bg-success">Enabled</span></td></tr>
                                <tr><td class="text-muted">Rate</td><td>${esc(s.penalty_rate || '2')}${s.penalty_type === 'fixed' ? ' (fixed)' : '%'}</td></tr>
                                <tr><td class="text-muted">Grace</td><td>${esc(s.penalty_grace_days || '30')} days</td></tr>
                            </table>`
                            : '<p class="text-muted small mb-0"><span class="badge bg-secondary">Disabled</span></p>'}
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-bell me-1"></i>Reminders</h6>
                        ${reminderEnabled
                            ? `<table class="table table-sm table-borderless mb-0 small">
                                <tr><td class="text-muted" style="width:40%">Status</td><td><span class="badge bg-success">Enabled</span></td></tr>
                                <tr><td class="text-muted">Frequency</td><td>${esc(s.overdue_reminder_frequency || 'monthly')}</td></tr>
                            </table>`
                            : '<p class="text-muted small mb-0"><span class="badge bg-secondary">Disabled</span></p>'}
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 ${smtpConfigured ? 'bg-light' : 'bg-warning bg-opacity-10 border-warning'}">
                    <div class="card-body">
                        <h6 class="fw-semibold ${smtpConfigured ? 'text-success' : 'text-warning'}"><i class="bi bi-envelope-at me-1"></i>Email</h6>
                        ${smtpConfigured
                            ? `<table class="table table-sm table-borderless mb-0 small">
                                <tr><td class="text-muted" style="width:40%">Server</td><td>${esc(s.smtp_host)}</td></tr>
                                <tr><td class="text-muted">From</td><td>${esc(s.smtp_user)}</td></tr>
                            </table>`
                            : '<p class="text-muted small mb-0"><span class="badge bg-warning text-dark">Not configured</span> You can set this up later.</p>'}
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-grid-3x3-gap me-1"></i>Modules</h6>
                        <p class="small mb-0"><span class="badge bg-success">${enabledModules}</span> modules enabled</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="alert alert-success mt-4 mb-0 text-center">
            <i class="bi bi-rocket-takeoff me-2"></i>
            <strong>Ready to go!</strong> Click <strong>"Launch My HOA System"</strong> below to complete setup.
        </div>`;
    }

    // ── Collect Step Data ──────────────────────────────────────────────────
    function collectStepData(step) {
        const data = {};
        switch (step) {
            case 1:
                data.company_name = document.getElementById('wiz-company-name')?.value?.trim() || '';
                data.hoa_address = document.getElementById('wiz-hoa-address')?.value?.trim() || '';
                data.hoa_contact_email = document.getElementById('wiz-contact-email')?.value?.trim() || '';
                data.hoa_contact_phone = document.getElementById('wiz-contact-phone')?.value?.trim() || '';
                data.tin_id = document.getElementById('wiz-tin')?.value?.trim() || '';
                data.dhsud_registration_number = document.getElementById('wiz-dhsud')?.value?.trim() || '';
                break;
            case 2:
                data.dues_billing_mode = document.querySelector('input[name="wiz-billing-mode"]:checked')?.value || 'per_sqm';
                data.pesos_per_sqm = document.getElementById('wiz-per-sqm')?.value || '8.00';
                data.flat_rate_amount = document.getElementById('wiz-flat-rate')?.value || '0.00';
                data.soa_cutoff_day = document.getElementById('wiz-cutoff-day')?.value || '17';
                data.esoa_generation_mode = document.getElementById('wiz-gen-mode')?.value || 'generate_only';
                data.hoa_billing_start_month = document.getElementById('wiz-hoa-start-month')?.value || String(new Date().getMonth() + 1);
                data.hoa_billing_start_year  = document.getElementById('wiz-hoa-start-year')?.value  || String(new Date().getFullYear());
                data.delinquency_unpaid_months_threshold = document.getElementById('wiz-delinq-threshold')?.value || '4';
                break;
            case 3:
                data.penalty_enabled = document.getElementById('wiz-penalty-enabled')?.checked ? '1' : '0';
                data.penalty_type = document.getElementById('wiz-penalty-type')?.value || 'percentage';
                data.penalty_rate = document.getElementById('wiz-penalty-rate')?.value || '2.00';
                data.penalty_grace_days = document.getElementById('wiz-grace-days')?.value || '30';
                data.penalty_cap_pct = document.getElementById('wiz-penalty-cap')?.value || '0';
                data.auto_calculate_late_fees = document.getElementById('wiz-auto-late')?.checked ? '1' : '0';
                data.late_fee_percentage = document.getElementById('wiz-late-pct')?.value || '5';
                data.late_fee_cap_days = document.getElementById('wiz-late-cap')?.value || '90';
                break;
            case 4:
                data.overdue_reminder_enabled = document.getElementById('wiz-reminder-enabled')?.checked ? '1' : '0';
                data.overdue_reminder_day = document.getElementById('wiz-reminder-day')?.value || '14';
                data.overdue_reminder_frequency = document.getElementById('wiz-reminder-freq')?.value || 'monthly';
                data.enable_collection_tracking = document.getElementById('wiz-collection-tracking')?.checked ? '1' : '0';
                break;
            case 5: {
                const host = document.getElementById('wiz-smtp-host')?.value?.trim() || '';
                const pass = document.getElementById('wiz-smtp-pass')?.value || '';
                if (host) data.smtp_host = host;
                data.smtp_port = document.getElementById('wiz-smtp-port')?.value || '587';
                data.smtp_secure = document.getElementById('wiz-smtp-secure')?.value || 'tls';
                const smtpUser = document.getElementById('wiz-smtp-user')?.value?.trim() || '';
                if (smtpUser) data.smtp_user = smtpUser;
                if (pass && pass !== '') data.smtp_pass = pass;
                break;
            }
            case 6:
                document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                    data[el.dataset.key] = el.checked ? '1' : '0';
                });
                data.module_properties_enabled = '1';
                break;
            case 7:
                break;
        }
        return data;
    }

    // ── Validate Step Data ─────────────────────────────────────────────────
    function validateStep(step, data) {
        switch (step) {
            case 1:
                if (!data.company_name) return 'Please enter your HOA / Subdivision name.';
                if (!data.hoa_contact_email) return 'Please enter a contact email address.';
                if (data.hoa_contact_email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.hoa_contact_email))
                    return 'Please enter a valid email address.';
                break;
            case 2:
                if (!data.hoa_billing_start_month || !data.hoa_billing_start_year ||
                    Number.parseInt(data.hoa_billing_start_year) < 2000 || Number.parseInt(data.hoa_billing_start_year) > 2100)
                    return 'Please set a valid HOA billing start month and year.';
                if (!data.delinquency_unpaid_months_threshold || Number.parseInt(data.delinquency_unpaid_months_threshold) < 1)
                    return 'Delinquency threshold must be at least 1 month.';
                if (data.dues_billing_mode === 'per_sqm' && (!data.pesos_per_sqm || Number.parseFloat(data.pesos_per_sqm) <= 0))
                    return 'Please enter a valid rate per square meter.';
                if (data.dues_billing_mode === 'flat_rate' && (!data.flat_rate_amount || Number.parseFloat(data.flat_rate_amount) <= 0))
                    return 'Please enter a valid flat rate amount.';
                break;
            case 5: {
                const host = data.smtp_host || wiz.settings.smtp_host || '';
                const user = data.smtp_user || wiz.settings.smtp_user || '';
                if (host && !user) return 'Please enter the SMTP username/email.';
                break;
            }
        }
        return null;
    }

    // ── Event Binding ──────────────────────────────────────────────────────
    function bindEvents(container) {
        container.querySelector('#wizard-next')?.addEventListener('click', () => doNext(container));
        container.querySelector('#wizard-prev')?.addEventListener('click', () => doPrev(container));
        container.querySelector('#wizard-skip-step')?.addEventListener('click', () => doSkipStep(container));
        container.querySelector('#wizard-launch')?.addEventListener('click', () => doLaunch(container));

        // Step indicator click
        container.querySelectorAll('.wizard-step-dot[data-step]').forEach(dot => {
            dot.addEventListener('click', () => {
                const target = Number.parseInt(dot.dataset.step, 10);
                if (target < wiz.currentStep) {
                    wiz.currentStep = target;
                    render(container);
                }
            });
        });
    }

    function bindStepEvents(step) {
        switch (step) {
            case 2:
                document.querySelectorAll('input[name="wiz-billing-mode"]').forEach(radio => {
                    radio.addEventListener('change', () => {
                        const isSqm = radio.value === 'per_sqm';
                        const sqmG = document.getElementById('wiz-sqm-rate-group');
                        const flatG = document.getElementById('wiz-flat-rate-group');
                        if (sqmG) sqmG.style.display = isSqm ? '' : 'none';
                        if (flatG) flatG.style.display = isSqm ? 'none' : '';
                        radio.closest('.card')?.classList.add('border-success');
                        document.querySelectorAll('input[name="wiz-billing-mode"]').forEach(r => {
                            if (r !== radio) r.closest('.card')?.classList.remove('border-success');
                        });
                    });
                });
                break;
            case 3:
                document.getElementById('wiz-penalty-enabled')?.addEventListener('change', function() {
                    const d = document.getElementById('wiz-penalty-details');
                    if (d) d.style.display = this.checked ? '' : 'none';
                });
                document.getElementById('wiz-penalty-type')?.addEventListener('change', function() {
                    const s = document.getElementById('wiz-penalty-suffix');
                    if (s) s.innerHTML = this.value === 'percentage' ? '%' : '&#8369;';
                });
                break;
            case 4:
                document.getElementById('wiz-reminder-enabled')?.addEventListener('change', function() {
                    const d = document.getElementById('wiz-reminder-details');
                    if (d) d.style.display = this.checked ? '' : 'none';
                });
                break;
            case 5:
                document.querySelectorAll('.wiz-smtp-preset').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const provider = btn.dataset.provider;
                        const preset = SMTP_PRESETS[provider];
                        if (!preset) return;
                        document.querySelectorAll('.wiz-smtp-preset').forEach(b => b.classList.replace('btn-success', 'btn-outline-secondary'));
                        btn.classList.replace('btn-outline-secondary', 'btn-success');
                        if (preset.host) {
                            document.getElementById('wiz-smtp-host').value = preset.host;
                            document.getElementById('wiz-smtp-port').value = preset.port;
                            document.getElementById('wiz-smtp-secure').value = preset.secure;
                        }
                        const note = document.getElementById('wiz-smtp-provider-note');
                        if (note) { note.innerHTML = preset.note; note.style.display = preset.note ? '' : 'none'; }
                    });
                });
                document.getElementById('wiz-smtp-toggle-pass')?.addEventListener('click', () => {
                    const input = document.getElementById('wiz-smtp-pass');
                    const icon = document.querySelector('#wiz-smtp-toggle-pass i');
                    if (input.type === 'password') { input.type = 'text'; icon.className = 'bi bi-eye-slash'; }
                    else { input.type = 'password'; icon.className = 'bi bi-eye'; }
                });
                break;
            case 6:
                document.getElementById('wiz-enable-all')?.addEventListener('click', () => {
                    document.querySelectorAll('.wiz-module-toggle:not(:disabled), .wiz-feature-toggle').forEach(el => {
                        el.checked = true;
                        const card = el.closest('.card');
                        if (card) { card.classList.add('border-success'); card.classList.remove('opacity-50'); }
                    });
                    document.querySelectorAll('.wiz-module-toggle[disabled]').forEach(el => {
                        const reqKey = el.dataset.requires;
                        if (reqKey) {
                            const parent = document.getElementById(`wiz-${reqKey}`);
                            if (parent?.checked) { el.disabled = false; el.checked = true; const c = el.closest('.card'); if (c) { c.classList.add('border-success'); c.classList.remove('opacity-50'); } }
                        }
                    });
                });
                document.getElementById('wiz-disable-all')?.addEventListener('click', () => {
                    document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                        if (el.closest('.card')?.querySelector('.badge.bg-success-subtle')) return;
                        el.checked = false; el.closest('.card')?.classList.remove('border-success');
                    });
                    document.querySelectorAll('.wiz-module-toggle[data-requires]').forEach(el => {
                        const parent = document.getElementById(`wiz-${el.dataset.requires}`);
                        if (!parent?.checked) { el.checked = false; el.disabled = true; const c = el.closest('.card'); if (c) { c.classList.remove('border-success'); c.classList.add('opacity-50'); } }
                    });
                });
                document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                    el.addEventListener('change', function() {
                        this.closest('.card')?.classList.toggle('border-success', this.checked);
                        const myKey = this.dataset.key;
                        if (!this.checked) {
                            document.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                                dep.checked = false; dep.disabled = true;
                                const c = dep.closest('.card'); if (c) { c.classList.remove('border-success'); c.classList.add('opacity-50'); }
                            });
                        }
                        if (this.checked) {
                            document.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                                dep.disabled = false; dep.closest('.card')?.classList.remove('opacity-50');
                            });
                        }
                    });
                });
                break;
        }
    }

    // ── Navigation Actions ─────────────────────────────────────────────────
    async function doNext(container) {
        if (wiz.saving) return;
        const data = collectStepData(wiz.currentStep);
        const error = validateStep(wiz.currentStep, data);
        if (error) { toast(error, 'warning'); return; }

        wiz.saving = true;
        const btn = container.querySelector('#wizard-next');
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...'; }

        const res = await api('save_wizard', { step: wiz.currentStep, settings: data });
        wiz.saving = false;
        if (btn) { btn.disabled = false; btn.innerHTML = 'Save & Continue <i class="bi bi-arrow-right ms-1"></i>'; }

        if (!res || res.status !== 'success') {
            toast(res?.message || 'Failed to save. Please try again.', 'danger');
            return;
        }

        Object.assign(wiz.settings, data);
        wiz.currentStep++;
        toast('Saved!', 'success');
        render(container);
    }

    function doPrev(container) {
        if (wiz.currentStep > 1) {
            wiz.currentStep--;
            render(container);
        }
    }

    async function doSkipStep(container) {
        if (wiz.currentStep <= 2) {
            toast('Steps 1 and 2 are required.', 'warning');
            return;
        }
        wiz.currentStep++;
        render(container);
    }

    async function doLaunch(container) {
        if (wiz.saving) return;
        wiz.saving = true;
        const btn = container.querySelector('#wizard-launch');
        if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Launching...'; }

        const res = await api('complete_wizard', {});
        wiz.saving = false;
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-rocket-takeoff me-2"></i>Launch My HOA System'; }

        if (!res || res.status !== 'success') {
            toast(res?.message || 'Failed to complete wizard.', 'danger');
            return;
        }

        toast('Setup complete! Your HOA system is ready.', 'success');
        // Reset state so dashboard reloads fresh
        wiz.loaded = false;
        if (_navigateFn) _navigateFn('dashboard');
    }

    function reset() {
        wiz.currentStep = 1;
        wiz.settings = {};
        wiz.saving = false;
        wiz.loaded = false;
    }

    return { init, render, reset };
})();
