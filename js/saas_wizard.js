/**
 * saas_wizard.js — Setup Wizard for SaaS Dashboard
 *
 * Runs the 9-step HOA setup wizard from the SaaS dashboard (hoaph.site).
 * Single source of truth — replaces the deprecated in-app wizard. Writes
 * directly to the tenant DB via SaaS API endpoints.
 *
 * 9-step guided wizard:
 *   1. Welcome & HOA Identity
 *   2. Monthly Dues & Billing
 *   3. Penalties & Late Fees
 *   4. Payment Reminders
 *   5. Email / SMTP Setup
 *   6. Modules & Features
 *   7. HOA Officers              (board roster — signatures deferred to Settings)
 *   8. Properties Import         (optional CSV bulk-load)
 *   9. Review & Launch           (Terms + DPA acceptance, multi-phase launch)
 */

const SaasWizard = (() => {
    'use strict';

    // --- State ---
    const wiz = {
        currentStep: 1,
        totalSteps: 10,
        settings: {},
        saving: false,
        loaded: false,
        // Step 7 — officers cache
        officers: [],
        officersLoading: false,
        officersDirtyId: null,
        // Step 8 — team & permissions invites (cached client-side until launch)
        team: [],
        teamLoading: false,
        teamDirtyId: null,
        // Step 9 — staged property rows from local CSV parse
        propertyRows: [],
        propertyImportErrors: [],
        propertiesImported: 0,
        propertiesImporting: false,
        // Server-truth count of properties actually in the tenant DB.
        // null = not yet fetched, -1 = tenant DB unreachable.
        propertyCountServer: null,
        propertyCountLoading: false,
        // Step 9 — acceptance + launch
        acceptTerms: false,
        acceptDpa: false,
        launching: false,
    };

    // -- Step Definitions ---------------------------------------------------
    const WIZARD_STEPS = [
        { num:  1, key: 'identity',   icon: 'bi-building',             title: 'HOA Identity',        desc: 'Tell us about your HOA' },
        { num:  2, key: 'billing',    icon: 'bi-receipt',              title: 'Monthly Dues',        desc: 'How you charge homeowners' },
        { num:  3, key: 'penalties',  icon: 'bi-exclamation-triangle', title: 'Penalties & Fees',    desc: 'Late payment policies' },
        { num:  4, key: 'reminders',  icon: 'bi-bell',                 title: 'Payment Reminders',   desc: 'Automated notices' },
        { num:  5, key: 'email',      icon: 'bi-envelope-at',          title: 'Email Setup',         desc: 'Configure your outgoing email' },
        { num:  6, key: 'modules',    icon: 'bi-grid-3x3-gap',         title: 'Features',            desc: 'Choose what to enable' },
        { num:  7, key: 'officers',   icon: 'bi-people-fill',          title: 'HOA Officers',        desc: 'Who serves on your current board' },
        { num:  8, key: 'team',       icon: 'bi-person-badge',         title: 'Team & Permissions',  desc: 'Invite property managers, accountants, etc.' },
        { num:  9, key: 'properties', icon: 'bi-houses',               title: 'Properties',          desc: 'Optional CSV bulk-import' },
        { num: 10, key: 'review',     icon: 'bi-rocket-takeoff',       title: 'Review & Launch',     desc: 'Confirm, accept terms, go live' },
    ];

    // Team role options - must mirror SAAS_WIZARD_TEAM_ROLES in PHP.
    const TEAM_ROLES = [
        { value: 'admin',     label: 'Admin',     desc: 'Full access (except billing/destructive ops)' },
        { value: 'manager',   label: 'Manager',   desc: 'Operational - properties, residents, tickets' },
        { value: 'treasurer', label: 'Treasurer', desc: 'Billing, payments, financial reports' },
        { value: 'auditor',   label: 'Auditor',   desc: 'Read-only across all modules. Least access, so this is the default.' },
    ];
    const TEAM_ROLE_DEFAULT = 'auditor';

    // Officer position options — must mirror SAAS_WIZARD_OFFICER_POSITIONS in PHP.
    const OFFICER_POSITIONS = [
        { value: 'president',      label: 'President' },
        { value: 'vice_president', label: 'Vice President' },
        { value: 'treasurer',      label: 'Treasurer' },
        { value: 'secretary',      label: 'Secretary' },
        { value: 'auditor',        label: 'Auditor' },
        { value: 'board_member',   label: 'Board Member' },
        { value: 'other',          label: 'Other (specify)' },
    ];

    const SMTP_PRESETS = {
        gmail:    { host: 'smtp.gmail.com',        port: 587, secure: 'tls', note: 'Use an <a href="https://myaccount.google.com/apppasswords" target="_blank">App Password</a> — not your regular password.' },
        outlook:  { host: 'smtp-mail.outlook.com', port: 587, secure: 'tls', note: 'Use your Outlook/Hotmail password or app password.' },
        yahoo:    { host: 'smtp.mail.yahoo.com',   port: 587, secure: 'tls', note: 'Generate an app password from Yahoo account settings.' },
        zoho:     { host: 'smtp.zoho.com',         port: 587, secure: 'tls', note: 'Use your Zoho Mail credentials.' },
        custom:   { host: '',                      port: 587, secure: 'tls', note: 'Enter your SMTP server details manually.' },
    };

    // --- Helpers ---
    function ordinal(n) {
        const v = Math.abs(parseInt(n, 10));
        if (!Number.isFinite(v)) return String(n);
        const teen = v % 100;
        if (teen >= 11 && teen <= 13) return v + 'th';
        switch (v % 10) {
            case 1: return v + 'st';
            case 2: return v + 'nd';
            case 3: return v + 'rd';
            default: return v + 'th';
        }
    }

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

    function showInlineError(msg) {
        const host = document.getElementById('wizard-step-content') || document.querySelector('.setup-wizard');
        if (!host) { toast(msg, 'danger'); return; }
        let el = document.getElementById('wiz-inline-alert');
        if (!el) {
            el = document.createElement('div');
            el.id = 'wiz-inline-alert';
            el.className = 'alert alert-danger';
            el.setAttribute('role', 'alert');
            host.prepend(el);
        }
        el.textContent = msg;
    }

    // -- Main Render --------------------------------------------------------
    async function render(container) {
        if (!wiz.loaded) {
            container.innerHTML = `<div class="d-flex align-items-center justify-content-center" style="min-height:60vh">
                <div class="text-center text-muted"><div class="spinner-border text-success mb-3"></div><p>Loading setup wizard...</p></div></div>`;
            const res = await api('get_wizard', {}, 'GET');
            if (res && res.code === 'provisioning') {
                toast('Your HOA system is still being set up. The wizard opens as soon as it is ready.', 'info');
                if (_navigateFn) _navigateFn('dashboard');
                return;
            }
            if (!res || res.status !== 'success') {
                container.innerHTML = '<div class="alert alert-danger m-4">Failed to load wizard data. Please try again.</div>';
                return;
            }
            wiz.settings = res.data.settings || {};
            wiz.currentStep = res.data.step || 1;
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

            <!-- Navigation: stays at the bottom of the screen, so Save & Continue is never below the fold -->
            <style>
                #wizard-nav { position: sticky; bottom: 0; z-index: 5; background: #fff; padding: 0.75rem 0.9rem;
                              border-top: 1px solid #e2e8f0; border-radius: 0 0 .5rem .5rem; margin-left: -4px; margin-right: -4px; }
                @media (max-width: 575.98px) {
                    #wizard-stepper .wizard-step-line { display: none; }
                    #wizard-stepper { gap: 0.25rem !important; }
                    #wizard-stepper .wizard-step-dot { width: 28px !important; height: 28px !important; font-size: 0.7rem !important; }
                    #wizard-nav .btn { padding-left: .75rem; padding-right: .75rem; }
                }
            </style>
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
            <p class="text-center small text-muted mt-3 mb-0">
                No need to finish today. Each step you save is kept, and your HOA system is already open to use.
                <a href="#dashboard" class="text-decoration-none">Finish later &rarr;</a>
            </p>
        </div>`;

        renderStepContent();
        bindEvents(container);

        // Steps 7 (officers) and 8 (team) need an async fetch on first
        // arrival; render the skeleton, then load and re-render once data is in.
        if (wiz.currentStep === 7 && !wiz.officersLoading && wiz.officers.length === 0) {
            loadOfficers(container);
        }
        if (wiz.currentStep === 8 && !wiz.teamLoading && wiz.team.length === 0) {
            loadTeam(container);
        }
        if (wiz.currentStep === 10 && !wiz.propertyCountLoading) {
            loadPropertyCount();
        }
    }

    // -- Render step content ------------------------------------------------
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
            case 7: el.innerHTML = stepOfficers(); break;
            case 8: el.innerHTML = stepTeam(); break;
            case 9: el.innerHTML = stepProperties(); break;
            case 10: el.innerHTML = stepReview(); break;
        }
        bindStepEvents(wiz.currentStep);
    }

    // -- Step 1: HOA Identity -----------------------------------------------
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

    // -- Step 2: Monthly Dues & Billing -------------------------------------
    function step2() {
        const s = wiz.settings;
        const mode = s.dues_billing_mode || 'per_sqm';
        const perSqm = s.pesos_per_sqm || '8.00';
        const flatRate = s.flat_rate_amount || '0.00';
        const cutoff = s.soa_cutoff_day || '17';
        const genMode = s.esoa_generation_mode || 'generate_only';
        const now = new Date();
        const billingStartMonth = parseInt(s.hoa_billing_start_month || (now.getMonth() + 1));
        const billingStartYear  = parseInt(s.hoa_billing_start_year  || now.getFullYear());
        const delinqThreshold   = parseInt(s.delinquency_unpaid_months_threshold || '4');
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
                        `<option value="${d}" ${parseInt(cutoff) === d ? 'selected' : ''}>${ordinal(d)} of the month</option>`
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

    // -- Step 3: Penalties & Late Fees --------------------------------------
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
                    <label class="form-label fw-semibold">Penalty ceiling</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="wiz-penalty-cap" value="${esc(cap)}" min="0" max="100" step="0.01">
                        <span class="input-group-text">%</span>
                    </div>
                    <div class="form-text">Stop the penalty once it reaches this percent of the original charge. 0 means no ceiling.</div>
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
                    <label class="form-label fw-semibold">Late-fee days</label>
                    <input type="number" class="form-control" id="wiz-late-cap" value="${esc(lateCap)}" min="0" max="365">
                    <div class="form-text">Stop adding late fees after this many days. 0 means they keep accruing.</div>
                </div>
            </div>
        </div>`;
    }

    // -- Step 4: Payment Reminders ------------------------------------------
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
                            `<option value="${d}" ${parseInt(day) === d ? 'selected' : ''}>${ordinal(d)} of each month</option>`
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

    // -- Step 5: Email / SMTP Setup -----------------------------------------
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
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-info-circle me-1"></i> <strong>Optional</strong> — HOAPH provides email delivery by default, so SOA statements, payment reminders, and password resets already work. Set up your own SMTP below for better branding and deliverability (mail sent as your HOA's own address instead of a shared one).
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
            <div class="col-12">
                <div class="card bg-light border-0">
                    <div class="card-body py-2 d-flex align-items-center gap-2 flex-wrap">
                        <input type="email" class="form-control form-control-sm" id="wiz-smtp-test-email"
                               style="max-width:260px" value="${esc(s.hoa_contact_email || '')}" placeholder="send test to...">
                        <button class="btn btn-sm btn-outline-primary" type="button" id="wiz-smtp-test-btn">
                            <i class="bi bi-send-check me-1"></i>Send Test Email
                        </button>
                        <span id="wiz-smtp-test-result" class="small"></span>
                    </div>
                </div>
            </div>
        </div>`;
    }

    // -- Step 6: Modules & Features -----------------------------------------
    function step6() {
        const s = wiz.settings;

        const modules = [
            { key: 'module_properties_enabled', icon: 'bi-houses', label: 'Properties & Owners', desc: 'Manage lots, blocks, owners', default: true, required: true, group: 'Core', plan: 'starter' },
            { key: 'module_payments_enabled',       icon: 'bi-credit-card',            label: 'Payments',       desc: 'Record and manage HOA payments',     default: true, group: 'Financials', plan: 'starter' },
            { key: 'module_payment_proofs_enabled', icon: 'bi-camera',                 label: 'Payment Proofs', desc: 'Upload proof-of-payment images',     default: false, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments', plan: 'professional' },
            { key: 'module_expenses_enabled',       icon: 'bi-wallet2',                label: 'Expenses',       desc: 'Track HOA expenses',                 default: false, group: 'Financials', plan: 'professional' },
            { key: 'module_budget_enabled',         icon: 'bi-clipboard-data',         label: 'Budget',         desc: 'Plan and track budgets',             default: false, group: 'Financials', plan: 'professional' },
            { key: 'module_refunds_enabled',        icon: 'bi-arrow-counterclockwise', label: 'Bond Refunds',   desc: 'Process construction bond refunds',  default: false, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments', plan: 'enterprise' },
            { key: 'module_invoices_enabled',       icon: 'bi-receipt',                label: 'Invoices',       desc: 'Create and send invoices',           default: true, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments', plan: 'starter' },
            { key: 'module_chart_of_accounts_enabled',  icon: 'bi-journal-text',         label: 'Chart of Accounts',  desc: 'Double-entry accounting',          default: false, group: 'Accounting', plan: 'enterprise' },
            { key: 'module_journal_entries_enabled',     icon: 'bi-pencil-square',        label: 'Journal Entries',    desc: 'Manual accounting entries',        default: false, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts', plan: 'enterprise' },
            { key: 'module_fund_transfers_enabled',      icon: 'bi-arrow-left-right',     label: 'Fund Transfers',     desc: 'Transfer funds between accounts',  default: false, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts', plan: 'enterprise' },
            { key: 'module_transaction_history_enabled', icon: 'bi-list-columns-reverse', label: 'General Ledger',     desc: 'View all transactions',            default: false, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts', plan: 'enterprise' },
            { key: 'module_financial_reports_enabled',   icon: 'bi-bar-chart-line',       label: 'Financial Reports',  desc: 'Balance sheet, P&L, cash flow',    default: false, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts', plan: 'enterprise' },
            { key: 'module_announcements_enabled',         icon: 'bi-megaphone',           label: 'Announcements',        desc: 'Post community announcements',      default: true, group: 'Community', plan: 'starter' },
            { key: 'module_events_enabled',                icon: 'bi-calendar-event',      label: 'Events',               desc: 'Community events calendar',         default: false, group: 'Community', plan: 'starter' },
            { key: 'module_violations_enabled',            icon: 'bi-exclamation-octagon', label: 'Violations & Fines',   desc: 'Track rule violations',             default: false, group: 'Community', plan: 'professional' },
            { key: 'module_stickers_enabled',              icon: 'bi-car-front',           label: 'Car Stickers',         desc: 'Vehicle registration management',   default: false, group: 'Community', plan: 'professional' },
            { key: 'module_concerns_enabled',              icon: 'bi-chat-dots',           label: 'Concerns / Tickets',   desc: 'Resident complaints tracking',      default: false, group: 'Community', plan: 'professional' },
            { key: 'module_communications_enabled',        icon: 'bi-envelope-paper',      label: 'Communications',       desc: 'Email templates, bulk messaging',   default: false, group: 'Community', plan: 'starter' },
            { key: 'module_construction_permits_enabled',  icon: 'bi-tools',               label: 'Construction Permits', desc: 'Construction bond approvals',       default: false, group: 'Community', plan: 'enterprise' },
            { key: 'module_inventory_enabled',   icon: 'bi-box-seam',       label: 'Inventory',            desc: 'Track HOA equipment and supplies',  default: false, group: 'Assets & Facilities', plan: 'enterprise' },
            { key: 'module_rentals_enabled',     icon: 'bi-tag',            label: 'Equipment Rentals',    desc: 'Rent equipment to homeowners',      default: false, group: 'Assets & Facilities', requires: 'module_inventory_enabled', requiresLabel: 'Inventory', plan: 'enterprise' },
            { key: 'module_bookings_enabled',    icon: 'bi-calendar-check', label: 'Facility Booking',     desc: 'Reserve clubhouses, pools, courts', default: false, group: 'Assets & Facilities', plan: 'enterprise' },
            { key: 'module_maintenance_enabled', icon: 'bi-wrench',         label: 'Maintenance Requests', desc: 'Track maintenance work orders',     default: false, group: 'Assets & Facilities', plan: 'enterprise' },
        ];

        const features = [
            { key: 'enable_membership_fee',  icon: 'bi-person-badge',      label: 'Membership Fee',  desc: 'Charge a one-time membership fee per owner', default: true, plan: 'starter' },
            { key: 'enable_fine_management', icon: 'bi-currency-exchange', label: 'Fine Management', desc: 'Manage violation fines and payments',        default: true, plan: 'professional' },
            { key: 'enable_tenant_tracking', icon: 'bi-people',            label: 'Tenant Tracking', desc: 'Track renters and non-owner occupants',      default: true, plan: 'starter' },
        ];

        const groupIcons = { 'Core': 'bi-shield-check', 'Financials': 'bi-cash-stack', 'Accounting': 'bi-calculator', 'Community': 'bi-people', 'Assets & Facilities': 'bi-building-gear' };

        const grouped = {};
        modules.forEach(m => { (grouped[m.group] = grouped[m.group] || []).push(m); });

        const groupsHtml = Object.entries(grouped).map(([group, mods]) => {
            const modsHtml = mods.map(m => {
                const checked = s[m.key] !== undefined ? s[m.key] === '1' : m.default;
                const parentChecked = m.requires ? (s[m.requires] !== undefined ? s[m.requires] === '1' : (modules.find(p => p.key === m.requires)?.default ?? true)) : true;
                const effectiveChecked = checked && parentChecked;
                // Only required (Core) modules are locked. Dependents stay togglable;
                // toggling them on auto-enables their parent chain (handled in change listener).
                const isLocked = !!m.required;
                const isFaded = !effectiveChecked && !!m.requires && !parentChecked;

                // There are no plan tiers: every module is included in the one per-property price.
                const planBadge = '';

                let badge = '';
                if (m.required) badge = ' <span class="badge bg-success-subtle text-success">Required</span>';
                else if (m.requires && !parentChecked) badge = ` <span class="text-danger" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> Enable <strong>${esc(m.requiresLabel)}</strong> first</span>`;
                else if (m.requires) badge = ` <span class="text-muted" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> ${esc(m.requiresLabel)}</span>`;

                return `
                <div class="col-md-6">
                    <div class="card h-100 ${effectiveChecked ? 'border-success' : ''} ${m.required ? 'bg-success bg-opacity-10' : ''} ${isFaded ? 'opacity-75' : ''}">
                        <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input wiz-module-toggle" type="checkbox" id="wiz-${m.key}"
                                    data-key="${m.key}" data-requires="${m.requires || ''}" ${m.required ? 'data-required="true"' : ''} ${effectiveChecked ? 'checked' : ''} ${isLocked ? 'disabled' : ''}>
                            </div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold small"><i class="bi ${m.icon} me-1 text-success"></i>${esc(m.label)}${planBadge}${badge}</div>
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
            <span class="d-block mt-1"><i class="bi bi-gift me-1"></i> Every module is included in the one price: ₱5 per property per month after your 14-day free trial.</span>
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>
        <h5 class="fw-bold mb-0"><i class="bi bi-grid-3x3 me-2 text-success"></i>System Modules</h5>
        <p class="form-text">There is no limit on properties. After your free trial you pay ₱5 for each property in your registry, each month.</p>
        ${groupsHtml}
        <hr class="my-3">
        <h5 class="fw-bold mb-3"><i class="bi bi-toggles me-2 text-success"></i>Feature Flags</h5>
        <div class="row g-2">
            ${features.map(f => {
                const checked = s[f.key] !== undefined ? s[f.key] === '1' : f.default;
                const fPlanBadge = '';
                return `
                <div class="col-md-6">
                    <div class="card h-100 ${checked ? 'border-success' : ''}">
                        <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input wiz-feature-toggle" type="checkbox" id="wiz-${f.key}" data-key="${f.key}" ${checked ? 'checked' : ''}>
                            </div>
                            <div class="flex-grow-1">
                                <div class="fw-semibold small"><i class="bi ${f.icon} me-1 text-success"></i>${esc(f.label)}${fPlanBadge}</div>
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

    // -- Step 7: HOA Officers ------------------------------------------------
    // Captures the board roster (name, position, email, phone). Signatures
    // are deferred to Settings post-launch (cross-host upload from SaaS to
    // tenant filesystem is intentionally avoided in the wizard).
    function stepOfficers() {
        const editing = wiz.officersDirtyId;
        const editingOfficer = editing
            ? (editing === 'new' ? { id: 0, position: 'president', position_label: '', full_name: '', email: '', phone: '' }
                                  : wiz.officers.find(o => o.id === editing))
            : null;

        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-people-fill me-1"></i>
            List your HOA's elected board officers. They appear in DHSUD reports
            and on Statements of Account. <strong>When you click Launch</strong>,
            officers with email addresses are automatically invited as system users
            with the appropriate role.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div id="wiz-officers-list">
            ${wiz.officersLoading
                ? '<div class="text-center py-4 text-muted"><div class="spinner-border spinner-border-sm me-2"></div>Loading officers…</div>'
                : (wiz.officers.length === 0
                    ? '<p class="text-muted text-center py-4 mb-0"><em>No officers added yet. Add your first one below.</em></p>'
                    : `<div class="table-responsive">
                        <table class="table table-sm align-middle">
                          <thead><tr><th>Position</th><th>Name</th><th>Email</th><th>Phone</th><th class="text-end">Actions</th></tr></thead>
                          <tbody>${wiz.officers.map(o => `
                            <tr>
                              <td><span class="badge bg-success bg-opacity-10 text-success">${esc(positionLabel(o))}</span></td>
                              <td>${esc(o.full_name || '')}</td>
                              <td>${esc(o.email || '')}</td>
                              <td>${esc(o.phone || '')}</td>
                              <td class="text-end">
                                <button class="btn btn-sm btn-outline-secondary me-1 wiz-officer-edit" data-id="${o.id}"><i class="bi bi-pencil"></i></button>
                                <button class="btn btn-sm btn-outline-danger wiz-officer-del" data-id="${o.id}"><i class="bi bi-trash"></i></button>
                              </td>
                            </tr>`).join('')}
                          </tbody>
                        </table>
                      </div>`)}
        </div>

        ${editingOfficer ? `
        <hr>
        <h6 class="fw-semibold mb-3"><i class="bi bi-${editingOfficer.id ? 'pencil' : 'plus-circle'} me-2 text-success"></i>${editingOfficer.id ? 'Edit Officer' : 'Add New Officer'}</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fw-semibold">Position <span class="text-danger">*</span></label>
                <select class="form-select" id="wiz-of-position">
                    ${OFFICER_POSITIONS.map(p => `<option value="${p.value}" ${editingOfficer.position === p.value ? 'selected' : ''}>${esc(p.label)}</option>`).join('')}
                </select>
            </div>
            <div class="col-md-6" id="wiz-of-label-wrap" style="${editingOfficer.position === 'other' ? '' : 'display:none'}">
                <label class="form-label fw-semibold">Custom Label <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="wiz-of-label" maxlength="100" value="${esc(editingOfficer.position_label || '')}" placeholder="e.g. Treasurer-elect">
            </div>
            <div class="col-12">
                <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="wiz-of-name" maxlength="150" value="${esc(editingOfficer.full_name || '')}" placeholder="e.g. Maria Santos">
            </div>
            <div class="col-md-7">
                <label class="form-label fw-semibold">Email</label>
                <input type="email" class="form-control" id="wiz-of-email" maxlength="255" value="${esc(editingOfficer.email || '')}" placeholder="officer@example.com">
                <div class="form-text">If provided, this officer will receive a system invite at launch.</div>
            </div>
            <div class="col-md-5">
                <label class="form-label fw-semibold">Phone</label>
                <input type="tel" class="form-control" id="wiz-of-phone" maxlength="50" value="${esc(editingOfficer.phone || '')}" placeholder="(043) 555-1234">
            </div>
        </div>
        <div class="text-end mt-3">
            <button class="btn btn-link text-muted me-2" id="wiz-of-cancel">Cancel</button>
            <button class="btn btn-success" id="wiz-of-save"><i class="bi bi-check-circle me-1"></i>Save Officer</button>
        </div>
        ` : `
        <div class="text-center mt-3">
            <button class="btn btn-outline-success" id="wiz-of-add"><i class="bi bi-plus-circle me-1"></i>Add Officer</button>
        </div>`}`;
    }

    function positionLabel(o) {
        if (o.position === 'other' && o.position_label) return o.position_label;
        const p = OFFICER_POSITIONS.find(x => x.value === o.position);
        return p ? p.label : (o.position || '');
    }

    // Step 8: Team & Permissions
    // Invite NON-officer admin users (property managers, accountants, ops
    // staff). Stored as JSON in tenant settings until Launch, where each
    // entry becomes a real `users` row with must_change_password=1.
    function stepTeam() {
        const editing = wiz.teamDirtyId;
        const editingMember = editing
            ? (editing === 'new'
                ? { id: 0, full_name: '', email: '', role: TEAM_ROLE_DEFAULT }
                : wiz.team.find(m => m.id === editing))
            : null;

        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-person-badge me-1"></i>
            Invite people who help <em>operate</em> your HOA but aren't board officers &mdash;
            property managers, bookkeepers, ops staff, etc. Each invitee gets a system
            user account with the role you choose. Officers (previous step) are invited
            automatically; this step is only for non-officer staff.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div id="wiz-team-list">
            ${wiz.teamLoading
                ? '<div class="text-center py-4 text-muted"><div class="spinner-border spinner-border-sm me-2"></div>Loading invites&hellip;</div>'
                : (wiz.team.length === 0
                    ? '<p class="text-muted text-center py-4 mb-0"><em>No additional team members yet. Add someone or skip to the next step.</em></p>'
                    : `<div class="table-responsive">
                        <table class="table table-sm align-middle">
                          <thead><tr><th>Name</th><th>Email</th><th>Role</th><th class="text-end">Actions</th></tr></thead>
                          <tbody>${wiz.team.map(m => `
                            <tr>
                              <td>${esc(m.full_name || '')}</td>
                              <td>${esc(m.email || '')}</td>
                              <td><span class="badge bg-success bg-opacity-10 text-success">${esc(roleLabel(m.role))}</span></td>
                              <td class="text-end">
                                <button class="btn btn-sm btn-outline-secondary me-1 wiz-team-edit" data-id="${m.id}"><i class="bi bi-pencil"></i></button>
                                <button class="btn btn-sm btn-outline-danger wiz-team-del" data-id="${m.id}"><i class="bi bi-trash"></i></button>
                              </td>
                            </tr>`).join('')}
                          </tbody>
                        </table>
                      </div>`)}
        </div>

        ${editingMember ? `
        <hr>
        <h6 class="fw-semibold mb-3"><i class="bi bi-${editingMember.id ? 'pencil' : 'plus-circle'} me-2 text-success"></i>${editingMember.id ? 'Edit Team Member' : 'Add Team Member'}</h6>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="wiz-tm-name" maxlength="150" value="${esc(editingMember.full_name || '')}" placeholder="e.g. Juan Dela Cruz">
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Email <span class="text-danger">*</span></label>
                <input type="email" class="form-control" id="wiz-tm-email" maxlength="255" value="${esc(editingMember.email || '')}" placeholder="staff@example.com">
            </div>
            <div class="col-12">
                <label class="form-label fw-semibold">Role <span class="text-danger">*</span></label>
                <div class="row g-2">
                    ${TEAM_ROLES.map(r => `
                    <div class="col-md-6">
                        <label class="card border ${editingMember.role === r.value ? 'border-success' : ''} h-100" style="cursor:pointer;">
                            <div class="card-body p-2">
                                <div class="form-check mb-0">
                                    <input class="form-check-input wiz-tm-role" type="radio" name="wiz-tm-role" value="${r.value}" ${editingMember.role === r.value ? 'checked' : ''}>
                                    <span class="form-check-label fw-semibold ms-1">${esc(r.label)}</span>
                                </div>
                                <div class="text-muted small ms-4">${esc(r.desc)}</div>
                            </div>
                        </label>
                    </div>`).join('')}
                </div>
            </div>
        </div>
        <div class="text-end mt-3">
            <button class="btn btn-link text-muted me-2" id="wiz-tm-cancel">Cancel</button>
            <button class="btn btn-success" id="wiz-tm-save"><i class="bi bi-check-circle me-1"></i>Save Invite</button>
        </div>
        ` : `
        <div class="text-center mt-3">
            <button class="btn btn-outline-success" id="wiz-tm-add"><i class="bi bi-plus-circle me-1"></i>Add Team Member</button>
        </div>`}`;
    }

    function roleLabel(role) {
        const r = TEAM_ROLES.find(x => x.value === role);
        return r ? r.label : (role || '');
    }

    // Mirror the server-side rules (handle_saas_save_wizard_properties) so bad
    // rows are visible BEFORE the user commits, not after. Returns a map of
    // 0-based row index -> human reason for the rows that would be skipped.
    function _validatePropertyRows(rows) {
        const issues = {};
        const seen = {};
        rows.forEach((r, i) => {
            const block = String(r.block ?? '').trim();
            const lot   = String(r.lot ?? '').trim();
            const area  = String(r.lot_area ?? '').trim();
            if (!/^\d+$/.test(block) || !/^\d+$/.test(lot)) {
                issues[i] = 'Block and lot must be whole numbers (e.g. 1, 2, 3).';
            } else if (area === '' || isNaN(Number(area)) || Number(area) <= 0) {
                issues[i] = 'Lot area must be greater than zero.';
            } else {
                const key = block + '|' + lot;
                if (seen[key]) issues[i] = `Duplicate of block ${block}, lot ${lot}.`;
                else seen[key] = true;
            }
        });
        return issues;
    }

    function stepProperties() {
        const totalRows = wiz.propertyRows.length;
        const errs = wiz.propertyImportErrors;
        const rowIssues = _validatePropertyRows(wiz.propertyRows);
        const issueCount = Object.keys(rowIssues).length;
        const validCount = totalRows - issueCount;
        return `
        <div class="alert alert-info alert-dismissible fade show small" role="alert">
            <i class="bi bi-houses me-1"></i>
            <strong>Optional:</strong> Bulk-import your lots from a CSV. You can also add properties one-by-one later from the dashboard.
            <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert"></button>
        </div>

        <div class="card mb-3">
            <div class="card-header py-2 fw-semibold">Add one property</div>
            <div class="card-body">
                <div class="row g-2">
                    <div class="col-6 col-md-2"><input class="form-control" id="wiz-prop-block" inputmode="numeric" placeholder="Block" aria-label="Block"></div>
                    <div class="col-6 col-md-2"><input class="form-control" id="wiz-prop-lot" inputmode="numeric" placeholder="Lot" aria-label="Lot"></div>
                    <div class="col-6 col-md-2"><input class="form-control" id="wiz-prop-area" inputmode="decimal" placeholder="Area (sqm)" aria-label="Lot area"></div>
                    <div class="col-6 col-md-3"><input class="form-control" id="wiz-prop-model" placeholder="Model (optional)" aria-label="Model"></div>
                    <div class="col-12 col-md-3"><input class="form-control" id="wiz-prop-owner" placeholder="Owner name (optional)" aria-label="Owner name"></div>
                </div>
                <button class="btn btn-outline-success btn-sm mt-2" id="wiz-prop-add-one" type="button"><i class="bi bi-plus-lg me-1"></i>Add property</button>
            </div>
        </div>

        <div class="border border-2 border-dashed rounded p-4 text-center mb-3" id="wiz-prop-drop">
            <i class="bi bi-cloud-arrow-up text-success mb-2" style="font-size:2.2rem;"></i>
            <h6 class="fw-semibold">Drop your CSV here or click to browse</h6>
            <p class="text-muted small mb-2">Required: <code>block</code>, <code>lot</code> (whole numbers), <code>lot_area</code>. Optional: <code>model</code>.</p>
            <input type="file" id="wiz-prop-file" accept=".csv,text/csv" class="d-none">
            <button class="btn btn-outline-success btn-sm" id="wiz-prop-browse"><i class="bi bi-folder2-open me-1"></i>Choose File</button>
            <div class="mt-2 small text-muted">
                <a href="data:text/csv;charset=utf-8,block%2Clot%2Clot_area%2Cmodel%0A1%2C1%2C150.5%2CDuplex%0A1%2C2%2C175%2CSingle%0A2%2C1%2C200%2CBungalow%0A" download="properties_template.csv">Download CSV template</a>
            </div>
        </div>

        ${totalRows > 0 ? `
        <div class="card mb-3">
            <div class="card-header py-2 d-flex align-items-center">
                <strong>${totalRows} row${totalRows === 1 ? '' : 's'} ready to import</strong>
                <button class="btn btn-sm btn-link text-danger ms-auto" id="wiz-prop-clear">Clear</button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive" style="max-height:240px">
                    <table class="table table-sm table-striped mb-0 small">
                        <thead><tr><th>#</th><th>Block</th><th>Lot</th><th>Area</th><th>Model</th><th>Owner</th><th></th></tr></thead>
                        <tbody>${wiz.propertyRows.slice(0, 200).map((r, i) => {
                            const bad = rowIssues[i];
                            return `<tr class="${bad ? 'table-warning' : ''}" ${bad ? `title="${esc(bad)}"` : ''}>
                                <td>${i + 1}</td><td>${esc(r.block)}</td><td>${esc(r.lot)}</td><td>${esc(String(r.lot_area || ''))}</td><td>${esc(r.model || '')}</td><td>${esc(r.owner_name || '')}</td>
                                <td>${bad ? '<i class="bi bi-exclamation-triangle-fill text-warning" title="' + esc(bad) + '"></i>' : ''}</td></tr>`;
                        }).join('')}
                        </tbody>
                    </table>
                </div>
                ${totalRows > 200 ? `<div class="text-muted small p-2">…and ${totalRows - 200} more.</div>` : ''}
            </div>
        </div>
        ` : ''}

        ${issueCount > 0 ? `
        <div class="alert alert-warning small">
            <i class="bi bi-exclamation-triangle me-1"></i>
            <strong>${issueCount} row${issueCount === 1 ? '' : 's'} will be skipped</strong> (highlighted above).
            Fix your CSV and re-upload, or import the ${validCount} valid row${validCount === 1 ? '' : 's'} now.
        </div>` : ''}

        ${errs.length > 0 ? `
        <div class="alert alert-warning small">
            <strong><i class="bi bi-exclamation-triangle me-1"></i>${errs.length} issue${errs.length === 1 ? '' : 's'} from the last import:</strong>
            <ul class="mb-0 mt-1">${errs.slice(0, 10).map(e => `<li>${esc(e)}</li>`).join('')}</ul>
            ${errs.length > 10 ? `<small>…and ${errs.length - 10} more.</small>` : ''}
        </div>` : ''}

        ${totalRows > 0 ? `
        <div class="text-end">
            <button class="btn btn-success" id="wiz-prop-import" ${wiz.propertiesImporting || validCount === 0 ? 'disabled' : ''}>
                ${wiz.propertiesImporting
                    ? '<span class="spinner-border spinner-border-sm me-1"></span>Importing…'
                    : `<i class="bi bi-cloud-upload me-1"></i>Import ${validCount} Propert${validCount === 1 ? 'y' : 'ies'}`}
            </button>
        </div>` : ''}

        ${wiz.propertiesImported > 0 ? `
        <div class="alert alert-success mt-3 mb-0 small">
            <i class="bi bi-check-circle me-1"></i><strong>${wiz.propertiesImported}</strong> properties imported successfully.
        </div>` : ''}`;
    }

    // -- Step 9: Review & Launch --------------------------------------------
    function stepReview() {
        const s = wiz.settings;
        const mode = s.dues_billing_mode || 'per_sqm';
        const penaltyEnabled = s.penalty_enabled === '1';
        const reminderEnabled = s.overdue_reminder_enabled === '1';
        const smtpConfigured = s.smtp_host && s.smtp_host !== 'smtp.example.com' && s.smtp_host !== '';
        const moduleKeys = Object.keys(s).filter(k => k.startsWith('module_') && k.endsWith('_enabled'));
        const enabledModules = moduleKeys.filter(k => s[k] === '1').length;
        const officerCount = wiz.officers.length;
        const officersWithEmail = wiz.officers.filter(o => o.email).length;

        // Server-truth property count. null = still loading / couldn't verify;
        // in that case we fall back to the optimistic client tally rather than
        // scaring the user with a false "0".
        const propCount = (typeof wiz.propertyCountServer === 'number' && wiz.propertyCountServer >= 0)
            ? wiz.propertyCountServer
            : null;
        let propCountHtml;
        if (wiz.propertyCountLoading && propCount === null) {
            propCountHtml = '<span class="spinner-border spinner-border-sm text-muted me-1"></span>Checking…';
        } else if (propCount === null) {
            propCountHtml = `<span class="badge bg-secondary">${wiz.propertiesImported}</span> imported`;
        } else if (propCount === 0) {
            propCountHtml = '<span class="badge bg-warning text-dark">0</span> registered';
        } else {
            propCountHtml = `<span class="badge bg-success">${propCount}</span> registered`;
        }

        return `
        ${propCount === 0 ? `
        <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div class="flex-grow-1">
                <strong>No properties registered yet.</strong>
                You can still launch, but you won't be able to assign homeowners until you add lots.
                Import them now, or do it later from <strong>Properties</strong> inside your HOA.
                <div class="mt-2">
                    <button class="btn btn-sm btn-warning" id="wiz-review-goto-properties">
                        <i class="bi bi-arrow-left me-1"></i>Back to Properties
                    </button>
                </div>
            </div>
        </div>` : ''}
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
                            <tr><td class="text-muted">Address</td><td>${esc(s.hoa_address || '—')}</td></tr>
                            <tr><td class="text-muted">Email</td><td>${esc(s.hoa_contact_email || '—')}</td></tr>
                            <tr><td class="text-muted">Phone</td><td>${esc(s.hoa_contact_phone || '—')}</td></tr>
                            <tr><td class="text-muted">TIN</td><td>${esc(s.tin_id || '—')}</td></tr>
                            <tr><td class="text-muted">DHSUD</td><td>${esc(s.dhsud_registration_number || '—')}</td></tr>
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
                            <tr><td class="text-muted">Cutoff</td><td>${ordinal(s.soa_cutoff_day || '17')} of the month</td></tr>
                            <tr><td class="text-muted">Billing start</td><td>${esc((['January','February','March','April','May','June','July','August','September','October','November','December'][(parseInt(s.hoa_billing_start_month, 10) || (new Date().getMonth() + 1)) - 1] || '') + ' ' + (s.hoa_billing_start_year || new Date().getFullYear()))}</td></tr>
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
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-people-fill me-1"></i>Officers</h6>
                        <p class="small mb-0">
                            <span class="badge bg-success">${officerCount}</span> officer${officerCount === 1 ? '' : 's'}
                            ${officersWithEmail > 0 ? `<span class="text-muted ms-2">(${officersWithEmail} will receive an invite)</span>` : ''}
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 bg-light">
                    <div class="card-body">
                        <h6 class="fw-semibold text-success"><i class="bi bi-person-badge me-1"></i>Team</h6>
                        <p class="small mb-0"><span class="badge bg-success">${wiz.team.length}</span> team member${wiz.team.length === 1 ? '' : 's'} will be invited</p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100 border-0 ${propCount === 0 ? 'bg-warning bg-opacity-10 border-warning' : 'bg-light'}">
                    <div class="card-body">
                        <h6 class="fw-semibold ${propCount === 0 ? 'text-warning' : 'text-success'}"><i class="bi bi-houses me-1"></i>Properties</h6>
                        <p class="small mb-0">${propCountHtml}</p>
                    </div>
                </div>
            </div>
        </div>

        <hr class="my-4">
        <h6 class="fw-semibold mb-3"><i class="bi bi-shield-check me-2 text-success"></i>Acceptance Required</h6>
        <div class="card border-success mb-2">
            <div class="card-body py-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="wiz-accept-terms" ${wiz.acceptTerms ? 'checked' : ''}>
                    <label class="form-check-label small" for="wiz-accept-terms">
                        I have read and agree to the <a href="/terms.html" target="_blank">Terms of Service</a> (version ${esc(wiz.termsVersion || '2026.12')}).
                    </label>
                </div>
            </div>
        </div>
        <div class="card border-success">
            <div class="card-body py-3">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="wiz-accept-dpa" ${wiz.acceptDpa ? 'checked' : ''}>
                    <label class="form-check-label small" for="wiz-accept-dpa">
                        I consent to processing of personal data per the <a href="/privacy.html" target="_blank">Data Privacy Notice</a> (RA 10173).
                    </label>
                </div>
            </div>
        </div>

        <div id="wiz-ready-banner" class="alert alert-success mt-4 mb-0 text-center ${wiz.acceptTerms && wiz.acceptDpa ? '' : 'd-none'}">
            <i class="bi bi-rocket-takeoff me-2"></i>
            <strong>Ready to go!</strong> Click <strong>"Launch My HOA System"</strong> below to complete setup.
        </div>`;
    }

    // -- Legacy alias kept so older code paths compile (renderStepContent
    // now switches on stepReview/stepOfficers/stepProperties directly).
    function step7() { return stepReview(); }
    // -- Collect Step Data --------------------------------------------------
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
            case 8:
            case 9:
            case 10:
                // Steps 7-10 don't write settings via save_wizard; they call
                // dedicated endpoints (save_wizard_officer, save_wizard_team,
                // save_wizard_properties, launch_hoa).
                break;
        }
        return data;
    }

    // -- Validate Step Data -------------------------------------------------
    // Returns the message for the first problem on this step, or null. The id of the field it is about is left in
    // wiz.errorField so the caller can mark that exact field (see markFieldError).
    function validateStep(step, data) {
        wiz.errorField = null;
        const bad = (field, message) => { wiz.errorField = field; return message; };
        switch (step) {
            case 1:
                if (!data.company_name) return bad('wiz-company-name', 'Please enter your HOA / Subdivision name.');
                if (!data.hoa_contact_email) return bad('wiz-contact-email', 'Please enter a contact email address.');
                if (data.hoa_contact_email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.hoa_contact_email))
                    return bad('wiz-contact-email', 'Please enter a valid email address.');
                break;
            case 3:
                if (parseFloat(data.penalty_rate) < 0) return bad('wiz-penalty-rate', 'Penalty and late-fee rates cannot be negative.');
                if (parseFloat(data.late_fee_percentage) < 0) return bad('wiz-late-pct', 'Penalty and late-fee rates cannot be negative.');
                break;
            case 2:
                if (!data.hoa_billing_start_month) return bad('wiz-hoa-start-month', 'Please set a valid HOA billing start month and year.');
                if (!data.hoa_billing_start_year ||
                    parseInt(data.hoa_billing_start_year) < 2000 || parseInt(data.hoa_billing_start_year) > 2100)
                    return bad('wiz-hoa-start-year', 'Please set a valid HOA billing start month and year.');
                if (!data.delinquency_unpaid_months_threshold || parseInt(data.delinquency_unpaid_months_threshold) < 1)
                    return bad('wiz-delinq-threshold', 'Delinquency threshold must be at least 1 month.');
                if (data.dues_billing_mode === 'per_sqm' && (!data.pesos_per_sqm || parseFloat(data.pesos_per_sqm) <= 0))
                    return bad('wiz-per-sqm', 'Please enter a valid rate per square meter.');
                if (data.dues_billing_mode === 'flat_rate' && (!data.flat_rate_amount || parseFloat(data.flat_rate_amount) <= 0))
                    return bad('wiz-flat-rate', 'Please enter a valid flat rate amount.');
                break;
            case 5: {
                const host = data.smtp_host || wiz.settings.smtp_host || '';
                const user = data.smtp_user || wiz.settings.smtp_user || '';
                if (host && !user) return bad('wiz-smtp-user', 'Please enter the SMTP username/email.');
                break;
            }
            case 10:
                if (!wiz.acceptTerms || !document.getElementById('wiz-accept-terms')?.checked)
                    return bad('wiz-accept-terms', 'Please accept the Terms of Service to continue.');
                if (!wiz.acceptDpa   || !document.getElementById('wiz-accept-dpa')?.checked)
                    return bad('wiz-accept-dpa', 'Please accept the Data Privacy Notice to continue.');
                break;
        }
        return null;
    }

    // Mark one field as the problem: red border, the message right under it, the cursor in it, and scrolled
    // into view. The message clears as soon as the person edits the field. A top-of-page alert alone left
    // them hunting for what was wrong.
    function markFieldError(fieldId, message) {
        const input = fieldId ? document.getElementById(fieldId) : null;
        if (!input) return;
        input.classList.add('is-invalid');
        const group = input.closest('.input-group');
        const holder = input.type === 'checkbox' ? (input.closest('.form-check') || input.parentElement) : null;
        let fb;
        if (holder) {
            fb = holder.querySelector(':scope > .invalid-feedback');
            if (!fb) { fb = document.createElement('div'); fb.className = 'invalid-feedback d-block'; holder.appendChild(fb); }
        } else {
            const anchor = group || input;
            fb = anchor.nextElementSibling;
            if (!fb?.classList?.contains('invalid-feedback')) {
                fb = document.createElement('div');
                fb.className = 'invalid-feedback' + (group ? ' d-block' : '');
                anchor.after(fb);
            }
        }
        fb.setAttribute('role', 'alert');
        fb.textContent = message;
        const clear = () => {
            input.classList.remove('is-invalid');
            fb.remove();
            document.getElementById('wiz-inline-alert')?.remove();
        };
        input.addEventListener(input.type === 'checkbox' ? 'change' : 'input', clear, { once: true });
        input.focus({ preventScroll: true });
        input.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }

    // -- Event Binding ------------------------------------------------------
    function bindEvents(container) {
        container.querySelector('#wizard-next')?.addEventListener('click', () => doNext(container));
        container.querySelector('#wizard-prev')?.addEventListener('click', () => doPrev(container));
        container.querySelector('#wizard-skip-step')?.addEventListener('click', () => doSkipStep(container));
        container.querySelector('#wizard-launch')?.addEventListener('click', () => doLaunch(container));

        // Step indicator click - allow free navigation to ANY step. The
        // user explicitly asked to be able to start at step 1 even after
        // partial progress; symmetrically we let them jump forward too.
        container.querySelectorAll('.wizard-step-dot[data-step]').forEach(dot => {
            dot.addEventListener('click', () => {
                const target = parseInt(dot.dataset.step);
                if (!Number.isFinite(target) || target < 1 || target > wiz.totalSteps) return;
                if (target === wiz.currentStep) return;
                wiz.currentStep = target;
                render(container);
                if (target === 7) loadOfficers(container);
                if (target === 8) loadTeam(container);
                // Step 10's property count is fetched by render()'s step-10 hook.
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
                document.getElementById('wiz-smtp-test-btn')?.addEventListener('click', async (e) => {
                    const btn = e.currentTarget;
                    const resultEl = document.getElementById('wiz-smtp-test-result');
                    // smtp_pass is left blank when the admin hasn't retyped it (the
                    // field only ever shows a masked placeholder for an already-saved
                    // password) — the backend falls back to the saved value itself.
                    const payload = {
                        smtp_host:   document.getElementById('wiz-smtp-host')?.value.trim() || '',
                        smtp_port:   document.getElementById('wiz-smtp-port')?.value || '587',
                        smtp_secure: document.getElementById('wiz-smtp-secure')?.value || 'tls',
                        smtp_user:   document.getElementById('wiz-smtp-user')?.value.trim() || '',
                        smtp_pass:   document.getElementById('wiz-smtp-pass')?.value || '',
                        test_email:  document.getElementById('wiz-smtp-test-email')?.value.trim() || '',
                    };
                    if (!payload.smtp_host || !payload.smtp_user) {
                        if (resultEl) { resultEl.className = 'small text-danger'; resultEl.textContent = 'Fill in host and username first.'; }
                        return;
                    }
                    btn.disabled = true;
                    const originalHtml = btn.innerHTML;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Testing...';
                    if (resultEl) { resultEl.className = 'small text-muted'; resultEl.textContent = ''; }
                    try {
                        const res = await api('test_wizard_smtp', payload, 'POST');
                        if (resultEl) {
                            resultEl.className = 'small ' + (res?.status === 'success' ? 'text-success' : 'text-danger');
                            resultEl.textContent = res?.message || 'Test failed.';
                        }
                    } catch (err) {
                        if (resultEl) { resultEl.className = 'small text-danger'; resultEl.textContent = 'Test failed. Please try again.'; }
                    } finally {
                        btn.disabled = false;
                        btn.innerHTML = originalHtml;
                    }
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
                        // Skip required modules - must always stay checked/enabled
                        if (el.dataset.required === 'true') return;
                        el.checked = false;
                        el.disabled = false; // keep togglable so user can re-enable individually
                        const card = el.closest('.card');
                        if (card) { card.classList.remove('border-success'); card.classList.remove('opacity-50'); }
                    });
                });
                document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                    el.addEventListener('change', function() {
                        this.closest('.card')?.classList.toggle('border-success', this.checked);
                        const myKey = this.dataset.key;
                        // When enabling a dependent, auto-enable its parent chain
                        if (this.checked && this.dataset.requires) {
                            let parentKey = this.dataset.requires;
                            const seen = new Set();
                            while (parentKey && !seen.has(parentKey)) {
                                seen.add(parentKey);
                                const parent = document.getElementById(`wiz-${parentKey}`);
                                if (!parent) break;
                                if (!parent.checked) {
                                    parent.checked = true;
                                    parent.closest('.card')?.classList.add('border-success');
                                    parent.closest('.card')?.classList.remove('opacity-50');
                                }
                                parentKey = parent.dataset.requires || null;
                            }
                        }
                        // When disabling a parent, uncheck dependents but keep them togglable
                        if (!this.checked) {
                            document.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                                if (dep.dataset.required === 'true') return;
                                dep.checked = false;
                                const c = dep.closest('.card'); if (c) { c.classList.remove('border-success'); }
                            });
                        }
                    });
                });
                break;
            case 7:
                bindOfficerEvents();
                break;
            case 8:
                bindTeamEvents();
                break;
            case 9:
                bindPropertyEvents();
                break;
            case 10:
                const syncReady = () => {
                    wiz.acceptTerms = !!document.getElementById('wiz-accept-terms')?.checked;
                    wiz.acceptDpa = !!document.getElementById('wiz-accept-dpa')?.checked;
                    document.getElementById('wiz-ready-banner')?.classList.toggle('d-none', !(wiz.acceptTerms && wiz.acceptDpa));
                };
                document.getElementById('wiz-accept-terms')?.addEventListener('change', syncReady);
                document.getElementById('wiz-accept-dpa')?.addEventListener('change', syncReady);
                document.getElementById('wiz-review-goto-properties')?.addEventListener('click', () => {
                    const c = document.querySelector('.setup-wizard')?.parentElement || document.body;
                    wiz.currentStep = 9;
                    render(c);
                });
                break;
        }
    }

    // -- Navigation Actions -------------------------------------------------
    async function doNext(container) {
        if (wiz.saving) return;
        const data = collectStepData(wiz.currentStep);
        const error = validateStep(wiz.currentStep, data);
            if (error) { showInlineError(error); markFieldError(wiz.errorField, error); toast(error, 'warning'); return; }

        // Steps 7 (officers) and 8 (properties) write via dedicated endpoints
        // already; doNext() just advances the wizard. Step 1-6 still POST
        // through save_wizard.
        if (wiz.currentStep < 7) {
            wiz.saving = true;
            const btn = container.querySelector('#wizard-next');
            if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...'; }

            const res = await api('save_wizard', { step: wiz.currentStep, settings: data });
            wiz.saving = false;
            if (btn) { btn.disabled = false; btn.innerHTML = 'Save & Continue <i class="bi bi-arrow-right ms-1"></i>'; }

            if (!res || res.status !== 'success') {
                showInlineError(res?.message || 'Failed to save. Please try again.');
                toast(res?.message || 'Failed to save. Please try again.', 'danger');
                return;
            }
            Object.assign(wiz.settings, data);
            toast('Saved!', 'success');
        }

        // Step 9 (properties): flush any staged CSV rows so "Save & Continue"
        // actually persists them. Previously, staged rows were silently dropped
        // unless the user also clicked the separate "Import" button — which is
        // exactly how uploaded properties went missing after launch.
        if (wiz.currentStep === 9 && wiz.propertyRows.length > 0) {
            const btn = container.querySelector('#wizard-next');
            if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing properties…'; }
            const r = await importStagedProperties();
            if (btn) { btn.disabled = false; btn.innerHTML = 'Save & Continue <i class="bi bi-arrow-right ms-1"></i>'; }
            if (r.hardError) {
                // Do NOT advance — the rows are still staged, nothing is lost.
                toast(r.message || 'Could not import your properties. Please try again.', 'danger');
                renderStepContent();
                return;
            }
            toast(`Imported ${r.inserted} properties${r.skipped ? ` (${r.skipped} skipped)` : ''}.`, 'success');
        }

        if (wiz.currentStep < wiz.totalSteps) {
            wiz.currentStep++;
            render(container);
            if (wiz.currentStep === 7) await loadOfficers(container);
            if (wiz.currentStep === 8) await loadTeam(container);
            // Step 10's property count is fetched by render()'s step-10 hook.
        }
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
        if (wiz.currentStep >= wiz.totalSteps) return;
        wiz.currentStep++;
        render(container);
        if (wiz.currentStep === 7) await loadOfficers(container);
        if (wiz.currentStep === 8) await loadTeam(container);
    }

    async function doLaunch(container) {
        if (wiz.launching) return;

        // Read final acceptance state
        wiz.acceptTerms = !!document.getElementById('wiz-accept-terms')?.checked;
        wiz.acceptDpa   = !!document.getElementById('wiz-accept-dpa')?.checked;
        if (!wiz.acceptTerms || !wiz.acceptDpa) {
            showInlineError('Please accept the Terms of Service and the Data Privacy Notice before launching.');
            markFieldError(document.getElementById('wiz-accept-terms')?.checked ? 'wiz-accept-dpa' : 'wiz-accept-terms',
                document.getElementById('wiz-accept-terms')?.checked ? 'Please accept the Data Privacy Notice to continue.' : 'Please accept the Terms of Service to continue.');
            toast('Please accept the Terms of Service AND the Data Privacy Notice to continue.', 'warning');
            return;
        }

        // Safety net: if the user reached launch with staged-but-unimported
        // rows (e.g. jumped here via the step dots), persist them before going
        // live so the "Registering properties…" phase is real, not cosmetic.
        if (wiz.propertyRows.length > 0) {
            const r = await importStagedProperties();
            if (r.hardError) {
                toast('We could not import your properties. Open the Properties step and retry before launching.', 'danger');
                return;
            }
        }

        wiz.launching = true;
        await runPhasedLaunch(container);
    }

    /**
     * Multi-phase launch UI. Replaces the wizard contents with a phased
     * progress display while the backend executes the atomic launch_hoa
     * call. Phases are visual only - the actual work runs server-side
     * inside one transactional flow.
     */
    async function runPhasedLaunch(container) {
        const phases = [
            { icon: 'bi-database',          label: 'Creating HOA instance…',           ms: 600 },
            { icon: 'bi-people-fill',       label: 'Inviting HOA officers…',           ms: 600 },
            { icon: 'bi-person-badge',      label: 'Inviting team members…',           ms: 500 },
            { icon: 'bi-houses',            label: 'Registering properties…',          ms: 500 },
            { icon: 'bi-receipt',           label: 'Setting billing defaults…',        ms: 600 },
            { icon: 'bi-shield-check',      label: 'Recording your acceptance…',       ms: 500 },
            { icon: 'bi-rocket-takeoff',    label: 'Applying your HOA configuration…', ms: 600 },
        ];

        const wrap = container.querySelector('.setup-wizard') || container;
        wrap.innerHTML = `
        <div class="text-center" style="padding:48px 16px;">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success bg-opacity-10 mb-4" style="width:88px;height:88px;">
                <i class="bi bi-rocket-takeoff text-success" style="font-size:2.4rem;"></i>
            </div>
            <h3 class="fw-bold mb-1">Launching your HOA system</h3>
            <p class="text-muted mb-4">This will only take a moment…</p>
            <ul class="list-unstyled text-start mx-auto" style="max-width:420px;" id="wiz-launch-phases">
                ${phases.map((p, i) => `
                <li class="d-flex align-items-center gap-3 py-2" id="wiz-phase-${i}">
                    <div class="d-flex align-items-center justify-content-center rounded-circle border border-secondary-subtle bg-light text-muted" style="width:36px;height:36px;">
                        <i class="bi ${p.icon}"></i>
                    </div>
                    <span class="text-muted flex-grow-1">${esc(p.label)}</span>
                    <span class="phase-status" data-i="${i}"></span>
                </li>`).join('')}
            </ul>
        </div>`;

        // Kick off the actual backend call in parallel with the visual phases
        const apiCall = api('launch_hoa', { accept_terms: 1, accept_dpa: 1 });

        for (let i = 0; i < phases.length; i++) {
            const li = document.getElementById(`wiz-phase-${i}`);
            if (li) {
                li.querySelector('.rounded-circle')?.classList.replace('text-muted', 'text-success');
                li.querySelector('.rounded-circle')?.classList.replace('bg-light', 'bg-success');
                li.querySelector('.rounded-circle')?.classList.add('text-white');
                const status = li.querySelector('.phase-status');
                if (status) status.innerHTML = '<span class="spinner-border spinner-border-sm text-success"></span>';
            }
            await new Promise(r => setTimeout(r, phases[i].ms));
            if (li) {
                const status = li.querySelector('.phase-status');
                if (status) status.innerHTML = '<i class="bi bi-check-circle-fill text-success"></i>';
                li.querySelector('span.text-muted')?.classList.replace('text-muted', 'text-dark');
            }
        }

        // Wait for backend
        const res = await apiCall;

        if (!res || res.status !== 'success') {
            wrap.innerHTML = `
            <div class="text-center" style="padding:48px 16px;">
                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger bg-opacity-10 mb-3" style="width:72px;height:72px;">
                    <i class="bi bi-x-circle text-danger" style="font-size:2rem;"></i>
                </div>
                <h4 class="fw-bold text-danger mb-2">Launch failed</h4>
                <p class="text-muted">${esc(res?.message || 'Unknown error.')}</p>
                <button class="btn btn-outline-secondary" id="wiz-launch-retry"><i class="bi bi-arrow-counterclockwise me-1"></i>Back to Review</button>
            </div>`;
            wrap.querySelector('#wiz-launch-retry')?.addEventListener('click', () => {
                wiz.launching = false;
                render(container);
            });
            return;
        }

        // Success - brief celebration, then bounce to dashboard
        wrap.innerHTML = `
        <div class="text-center" style="padding:48px 16px;">
            <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-success mb-3" style="width:88px;height:88px;">
                <i class="bi bi-check-circle text-white" style="font-size:2.6rem;"></i>
            </div>
            <h3 class="fw-bold text-success mb-2">Your HOA is live!</h3>
            <p class="text-muted mb-3">${esc(res.message || 'Setup complete.')}</p>
            ${res.summary?.officers_invited ? `<p class="small text-muted mb-2">
                <i class="bi bi-envelope-check me-1"></i>${res.summary.officers_invited} officer invitation(s) sent.
            </p>` : ''}
            ${typeof res.summary?.property_count === 'number' && res.summary.property_count >= 0 ? `<p class="small text-muted mb-3">
                <i class="bi bi-houses me-1"></i>${res.summary.property_count} propert${res.summary.property_count === 1 ? 'y' : 'ies'} registered.
            </p>` : ''}
            <button class="btn btn-success btn-lg" id="wiz-go-dashboard"><i class="bi bi-speedometer2 me-2"></i>Go to Dashboard</button>
        </div>`;
        const goto = () => { wiz.loaded = false; if (_navigateFn) _navigateFn('dashboard'); };
        wrap.querySelector('#wiz-go-dashboard')?.addEventListener('click', goto);
        setTimeout(goto, 2500);
    }

    function reset() {
        wiz.currentStep = 1;
        wiz.settings = {};
        wiz.saving = false;
        wiz.loaded = false;
        wiz.officers = [];
        wiz.officersDirtyId = null;
        wiz.team = [];
        wiz.teamDirtyId = null;
        wiz.propertyRows = [];
        wiz.propertyImportErrors = [];
        wiz.propertiesImported = 0;
        wiz.propertyCountServer = null;
        wiz.propertyCountLoading = false;
        wiz.acceptTerms = false;
        wiz.acceptDpa = false;
        wiz.launching = false;
    }

    // ── Step 7 helpers: Officers ────────────────────────────────────────────
    // Step 10 helper: server-truth property count.
    // Fetches the real number of properties in the tenant DB so the Review
    // step reflects what actually landed — not the optimistic client tally.
    async function loadPropertyCount() {
        wiz.propertyCountLoading = true;
        renderStepContent();
        const res = await api('get_wizard_properties_summary', {}, 'GET');
        wiz.propertyCountLoading = false;
        wiz.propertyCountServer = (res && res.status === 'success' && res.data
            && typeof res.data.count === 'number') ? res.data.count : null;
        renderStepContent();
    }

    async function loadOfficers(container) {
        wiz.officersLoading = true;
        renderStepContent();
        const res = await api('get_wizard_officers', {}, 'GET');
        wiz.officersLoading = false;
        wiz.officers = (res && res.status === 'success') ? (res.data || []) : [];
        renderStepContent();
    }

    function bindOfficerEvents() {
        const container = document.querySelector('.setup-wizard')?.parentElement || document;

        document.getElementById('wiz-of-add')?.addEventListener('click', () => {
            wiz.officersDirtyId = 'new';
            renderStepContent();
        });
        document.getElementById('wiz-of-cancel')?.addEventListener('click', () => {
            wiz.officersDirtyId = null;
            renderStepContent();
        });
        document.getElementById('wiz-of-position')?.addEventListener('change', function() {
            const wrap = document.getElementById('wiz-of-label-wrap');
            if (wrap) wrap.style.display = this.value === 'other' ? '' : 'none';
        });
        document.querySelectorAll('.wiz-officer-edit').forEach(btn => {
            btn.addEventListener('click', () => {
                wiz.officersDirtyId = parseInt(btn.dataset.id);
                renderStepContent();
            });
        });
        document.querySelectorAll('.wiz-officer-del').forEach(btn => {
            btn.addEventListener('click', async () => {
                const id = parseInt(btn.dataset.id);
                if (!confirm('Remove this officer?')) return;
                const res = await api('delete_wizard_officer', { id });
                if (res && res.status === 'success') {
                    wiz.officers = wiz.officers.filter(o => o.id !== id);
                    renderStepContent();
                    toast('Officer removed.', 'success');
                } else {
                    toast(res?.message || 'Failed to remove.', 'danger');
                }
            });
        });
        document.getElementById('wiz-of-save')?.addEventListener('click', async () => {
            const id = wiz.officersDirtyId === 'new' ? 0 : wiz.officersDirtyId;
            const payload = {
                id,
                position:       document.getElementById('wiz-of-position')?.value || 'president',
                position_label: document.getElementById('wiz-of-label')?.value?.trim() || '',
                full_name:      document.getElementById('wiz-of-name')?.value?.trim() || '',
                email:          document.getElementById('wiz-of-email')?.value?.trim() || '',
                phone:          document.getElementById('wiz-of-phone')?.value?.trim() || '',
            };
            if (!payload.full_name) { toast('Officer name is required.', 'warning'); return; }
            if (payload.position === 'other' && !payload.position_label) { toast('Custom label is required for "other".', 'warning'); return; }
            const res = await api('save_wizard_officer', payload);
            if (res && res.status === 'success') {
                toast('Officer saved.', 'success');
                wiz.officersDirtyId = null;
                await loadOfficers(container);
            } else {
                toast(res?.message || 'Failed to save officer.', 'danger');
            }
        });
    }

    // ── Step 8 helpers: Properties CSV ──────────────────────────────────────────
    function _csvParse(text) {
        const rows = [];
        const errors = [];
        if (!text || !text.trim()) return { rows, errors };

        // Robust CSV: quoted fields, escaped quotes, CRLF/LF handling.
        const lines = [];
        let cur = '', inQ = false;
        for (let i = 0; i < text.length; i++) {
            const c = text[i];
            if (c === '"') { inQ = !inQ; cur += c; continue; }
            if ((c === '\n' || c === '\r') && !inQ) {
                if (c === '\r' && text[i + 1] === '\n') i++;
                if (cur.trim() !== '' || cur === '') lines.push(cur);
                cur = '';
                continue;
            }
            cur += c;
        }
        if (cur !== '') lines.push(cur);

        if (lines.length === 0) return { rows, errors };

        const splitRow = (row) => {
            const out = []; let s = '', q = false;
            for (let i = 0; i < row.length; i++) {
                const c = row[i];
                if (c === '"') {
                    if (q && row[i + 1] === '"') { s += '"'; i++; continue; }
                    q = !q; continue;
                }
                if (c === ',' && !q) { out.push(s); s = ''; continue; }
                s += c;
            }
            out.push(s);
            return out;
        };

        const headers = splitRow(lines.shift()).map(h => h.trim().toLowerCase());
        const required = ['block', 'lot', 'lot_area'];
        for (const r of required) {
            if (!headers.includes(r)) {
                errors.push(`Missing required column: "${r}".`);
            }
        }
        if (errors.length > 0) return { rows, errors };

        const dataLines = lines.filter(l => l.trim() !== '');
        if (dataLines.length > 2000) {
            errors.push(`File has ${dataLines.length} rows; only the first 2,000 will be imported.`);
        }

        for (let i = 0; i < Math.min(dataLines.length, 2000); i++) {
            const cols = splitRow(dataLines[i]);
            const row = {};
            headers.forEach((h, j) => { row[h] = (cols[j] ?? '').trim(); });
            rows.push(row);
        }
        return { rows, errors };
    }

    function bindPropertyEvents() {
        document.getElementById('wiz-prop-add-one')?.addEventListener('click', () => {
            const row = {
                block: document.getElementById('wiz-prop-block')?.value?.trim() || '',
                lot: document.getElementById('wiz-prop-lot')?.value?.trim() || '',
                lot_area: document.getElementById('wiz-prop-area')?.value?.trim() || '',
                model: document.getElementById('wiz-prop-model')?.value?.trim() || '',
                owner_name: document.getElementById('wiz-prop-owner')?.value?.trim() || '',
            };
            const issue = _validatePropertyRows([row])[0];
            if (issue) { showInlineError(issue); return; }
            wiz.propertyRows.push(row);
            renderStepContent();
        });
        const file = document.getElementById('wiz-prop-file');
        document.getElementById('wiz-prop-browse')?.addEventListener('click', () => file?.click());
        document.getElementById('wiz-prop-clear')?.addEventListener('click', () => {
            wiz.propertyRows = []; wiz.propertyImportErrors = [];
            renderStepContent();
        });
        file?.addEventListener('change', async (e) => {
            const f = e.target.files?.[0];
            if (!f) return;
            if (f.size > 5 * 1024 * 1024) { toast('CSV file too large (max 5 MB).', 'warning'); return; }
            const txt = await f.text();
            const parsed = _csvParse(txt);
            wiz.propertyRows = parsed.rows;
            wiz.propertyImportErrors = parsed.errors;
            renderStepContent();
            toast(`${parsed.rows.length} rows ready to import.`, 'success');
        });
        document.getElementById('wiz-prop-import')?.addEventListener('click', async () => {
            if (wiz.propertyRows.length === 0) return;
            const r = await importStagedProperties();
            if (r.hardError) {
                toast(r.message || 'Import failed.', 'danger');
            } else {
                toast(`Imported ${r.inserted} properties${r.skipped ? ` (${r.skipped} skipped)` : ''}.`, 'success');
            }
            renderStepContent();
        });
    }

    /**
     * Persist any staged (parsed-but-not-yet-imported) CSV rows to the tenant
     * DB. Shared by the explicit "Import" button, by "Save & Continue" on the
     * properties step, and by the launch safety-net so staged rows can never be
     * silently dropped.
     *
     * Returns { hardError, inserted, skipped, message }. `hardError` means the
     * request itself failed (network / 5xx) and the caller should block
     * navigation/launch — the rows stay staged so nothing is lost. Per-row
     * skips/validation issues are NOT hard errors; they surface inline.
     */
    async function importStagedProperties() {
        if (wiz.propertyRows.length === 0) {
            return { hardError: false, inserted: 0, skipped: 0 };
        }
        wiz.propertiesImporting = true;
        renderStepContent();
        const res = await api('save_wizard_properties', { rows: wiz.propertyRows });
        wiz.propertiesImporting = false;
        if (res && res.status === 'success') {
            wiz.propertiesImported += (res.inserted || 0);
            if (typeof res.total === 'number') wiz.propertyCountServer = res.total;
            wiz.propertyRows = [];
            wiz.propertyImportErrors = res.errors || [];
            return { hardError: false, inserted: res.inserted || 0, skipped: res.skipped || 0 };
        }
        return { hardError: true, inserted: 0, skipped: 0, message: res?.message || 'Import failed.' };
    }

    // Step 8 helpers: Team & Permissions
    async function loadTeam(container) {
        wiz.teamLoading = true;
        renderStepContent();
        const res = await api('get_wizard_team', {}, 'GET');
        wiz.teamLoading = false;
        wiz.team = (res && res.status === 'success') ? (res.data || []) : [];
        renderStepContent();
    }

    function bindTeamEvents() {
        document.getElementById('wiz-tm-add')?.addEventListener('click', () => {
            wiz.teamDirtyId = 'new';
            renderStepContent();
        });
        document.getElementById('wiz-tm-cancel')?.addEventListener('click', () => {
            wiz.teamDirtyId = null;
            renderStepContent();
        });
        document.querySelectorAll('.wiz-team-edit').forEach(btn => {
            btn.addEventListener('click', () => {
                wiz.teamDirtyId = parseInt(btn.dataset.id);
                renderStepContent();
            });
        });
        document.querySelectorAll('.wiz-team-del').forEach(btn => {
            btn.addEventListener('click', async () => {
                const id = parseInt(btn.dataset.id);
                if (!confirm('Remove this team invite?')) return;
                const res = await api('delete_wizard_team', { id });
                if (res && res.status === 'success') {
                    wiz.team = res.data || wiz.team.filter(m => m.id !== id);
                    renderStepContent();
                    toast('Invite removed.', 'success');
                } else {
                    toast(res?.message || 'Failed to remove.', 'danger');
                }
            });
        });
        // Visual hint on selected role card
        document.querySelectorAll('.wiz-tm-role').forEach(radio => {
            radio.addEventListener('change', function() {
                document.querySelectorAll('.wiz-tm-role').forEach(r => {
                    const card = r.closest('.card');
                    if (card) card.classList.toggle('border-success', r.checked);
                });
            });
        });
        document.getElementById('wiz-tm-save')?.addEventListener('click', async () => {
            const id = wiz.teamDirtyId === 'new' ? 0 : wiz.teamDirtyId;
            const role = document.querySelector('.wiz-tm-role:checked')?.value || TEAM_ROLE_DEFAULT;
            const payload = {
                id,
                full_name: document.getElementById('wiz-tm-name')?.value?.trim() || '',
                email:     document.getElementById('wiz-tm-email')?.value?.trim().toLowerCase() || '',
                role,
            };
            if (!payload.full_name) { toast('Full name is required.', 'warning'); return; }
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(payload.email)) {
                toast('Please enter a valid email.', 'warning'); return;
            }
            const res = await api('save_wizard_team', payload);
            if (res && res.status === 'success') {
                wiz.team = res.data || wiz.team;
                wiz.teamDirtyId = null;
                renderStepContent();
                toast('Invite saved.', 'success');
            } else {
                toast(res?.message || 'Failed to save invite.', 'danger');
            }
        });
    }

    return { init, render, reset };
})();
