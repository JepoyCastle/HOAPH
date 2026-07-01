/**
 * Setup Wizard Module — First-login configuration for new HOA tenants.
 *
 * 10-step guided onboarding:
 *   1.  Welcome & HOA Identity   (organization details, address, fiscal/timezone)
 *   2.  HOA Officers / Board     (officer roster used in DHSUD reports & SOA signatures)
 *   3.  Team & Permissions       (invite admins, treasurers, auditors)
 *   4.  Monthly Dues & Billing   (rate model, billing start date, delinquency)
 *   5.  Penalties & Late Fees    (late-payment policy, effective date)
 *   6.  Email / SMTP Setup       (provider preset, from-name, language)
 *   7.  Payment Reminders        (cadence, due-day offset)
 *   8.  Modules & Chart of Accts (feature toggles, optional COA seed)
 *   9.  Properties Import        (CSV upload to seed lots/blocks)
 *   10. Review, Terms & Launch   (consolidated review + ToS / DPA acceptance)
 *
 * Designed for users who have never operated an HOA management system before:
 * every step opens with a plain-language explainer, includes contextual help,
 * and never assumes prior knowledge of HOA jargon, accounting, or DHSUD/RA9904
 * compliance.
 */

// ── State ──────────────────────────────────────────────────────────────────
App.setupWizardState = {
    currentStep: 1,
    totalSteps: 10,
    settings: {},
    dirty: {},               // Unsaved changes per step
    saving: false,
    smtpTesting: false,
    smtpVerified: false,
    loaded: false,

    // Step-2 (Officers) — roster fetched from get_hoa_officers
    officers: [],
    officersLoading: false,
    officersDirtyId: null,    // currently-edited officer id ('new' or numeric)

    // Step-3 (Team) — counts + invite-result feedback
    teamCounts: { admins: 0, total: 0 },
    teamInviting: false,

    // Step-8 (Modules) — COA seed status
    coaCount: 0,
    coaSeeding: false,

    // Step-9 (Properties) — CSV staging
    propertyRows: [],         // parsed rows awaiting import
    propertiesCount: 0,
    propertiesImporting: false,
    propertyImportErrors: [],

    // Step-10 (Review) — terms/DPA acceptance
    acceptTerms: false,
    acceptDpa: false,
    launching: false,
};

// ── Step Definitions ───────────────────────────────────────────────────────
// Each step has a `key` matching the backend `wizard_step_<key>_completed_at`
// settings key, and a `mandatory` flag used by the skip-step gate.
const WIZARD_STEPS = [
    { num: 1,  key: 'identity',   icon: 'bi-building',              title: 'HOA Identity',           desc: "Tell us about your homeowners association",          mandatory: true  },
    { num: 2,  key: 'officers',   icon: 'bi-people-fill',           title: 'HOA Officers',           desc: 'Who serves on your current board',                    mandatory: false },
    { num: 3,  key: 'team',       icon: 'bi-person-plus',           title: 'Team & Permissions',     desc: 'Invite the people who will operate the system',       mandatory: false },
    { num: 4,  key: 'billing',    icon: 'bi-receipt',               title: 'Monthly Dues',           desc: 'How dues are computed and when billing starts',       mandatory: true  },
    { num: 5,  key: 'penalties',  icon: 'bi-exclamation-triangle',  title: 'Penalties & Fees',       desc: 'Late-payment policy (optional but recommended)',      mandatory: false },
    { num: 6,  key: 'email',      icon: 'bi-envelope-at',           title: 'Email Setup',            desc: 'Outbound email for SOAs and reminders',               mandatory: false },
    { num: 7,  key: 'reminders',  icon: 'bi-bell',                  title: 'Payment Reminders',      desc: 'When automated reminders are sent',                   mandatory: false },
    { num: 8,  key: 'modules',    icon: 'bi-grid-3x3-gap',          title: 'Modules & Accounting',   desc: 'Choose features, optionally seed accounting',         mandatory: false },
    { num: 9,  key: 'properties', icon: 'bi-houses',                title: 'Properties Import',      desc: 'Upload your lots, blocks, and ownership',             mandatory: false },
    { num: 10, key: 'review',     icon: 'bi-rocket-takeoff',        title: 'Review & Launch',        desc: 'Confirm settings, accept terms, go live',             mandatory: true  },
];

// ── Step → render-function map ─────────────────────────────────────────────
// Centralised so adding/reordering steps does not require touching switch
// statements in render/collect/validate/bind.
const WIZARD_STEP_HANDLERS = {
    1:  { render: '_wizardStep1',          collect: '_wizardCollectStep1',  validate: '_wizardValidateStep1',  bind: '_wizardBindStep1'  },
    2:  { render: '_wizardStepOfficers',   collect: null,                    validate: null,                    bind: '_wizardBindStepOfficers' },
    3:  { render: '_wizardStepTeam',       collect: null,                    validate: null,                    bind: '_wizardBindStepTeam' },
    4:  { render: '_wizardStep2',          collect: '_wizardCollectStep4',  validate: '_wizardValidateStep4',  bind: '_wizardBindStep4'  },
    5:  { render: '_wizardStep3',          collect: '_wizardCollectStep5',  validate: null,                    bind: '_wizardBindStep5'  },
    6:  { render: '_wizardStep5',          collect: '_wizardCollectStep6',  validate: '_wizardValidateStep6',  bind: '_wizardBindStep6'  },
    7:  { render: '_wizardStep4',          collect: '_wizardCollectStep7',  validate: null,                    bind: '_wizardBindStep7'  },
    8:  { render: '_wizardStep6',          collect: '_wizardCollectStep8',  validate: null,                    bind: '_wizardBindStep8'  },
    9:  { render: '_wizardStepProperties', collect: null,                    validate: null,                    bind: '_wizardBindStepProperties' },
    10: { render: '_wizardStep7',          collect: null,                    validate: '_wizardValidateStep10', bind: '_wizardBindStep10' },
};

// ── SMTP Provider Presets ──────────────────────────────────────────────────
const SMTP_PRESETS = {
    gmail:    { host: 'smtp.gmail.com',        port: 587, secure: 'tls', note: 'Use an <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">App Password</a> — not your regular password.' },
    outlook:  { host: 'smtp-mail.outlook.com', port: 587, secure: 'tls', note: 'Use your Outlook/Hotmail password or app password.' },
    yahoo:    { host: 'smtp.mail.yahoo.com',   port: 587, secure: 'tls', note: 'Generate an app password from Yahoo account settings.' },
    zoho:     { host: 'smtp.zoho.com',         port: 587, secure: 'tls', note: 'Use your Zoho Mail credentials.' },
    custom:   { host: '',                      port: 587, secure: 'tls', note: 'Enter your SMTP server details manually.' },
};

// ── Main Render ────────────────────────────────────────────────────────────
App.renderSetupWizardPage = async function(container) {
    const st = this.setupWizardState;

    // Load wizard data if not yet loaded
    if (!st.loaded) {
        container.innerHTML = `<div class="d-flex align-items-center justify-content-center" style="min-height:60vh">
            <div class="text-center text-muted">
                <div class="spinner-border text-success mb-3" role="status">
                    <span class="visually-hidden">Loading setup wizard…</span>
                </div>
                <p>Loading setup wizard…</p>
            </div></div>`;

        // Run base + extension fetches in parallel.
        const [baseRes, extRes] = await Promise.all([
            this.api('get_setup_wizard', {}, 'GET'),
            this.api('get_wizard_extension_data', {}, 'GET').catch(() => null),
        ]);
        if (!baseRes || baseRes.status !== 'success') {
            container.innerHTML = `<div class="alert alert-danger m-4">
                <h5 class="mb-1"><i class="bi bi-exclamation-octagon me-2"></i>Could not load the setup wizard</h5>
                <p class="mb-0 small">${this.sanitizeHTML(baseRes?.message || 'Please refresh the page or contact support.')}</p>
            </div>`;
            return;
        }
        st.settings = baseRes.data.settings || {};

        if (extRes && extRes.status === 'success' && extRes.data) {
            // Merge extension settings (does not overwrite base values).
            Object.assign(st.settings, extRes.data.settings || {});
            const counts = extRes.data.counts || {};
            st.teamCounts = {
                admins: Number.parseInt(counts.admins || 0, 10),
                total:  Number.parseInt(counts.total_users || 0, 10),
            };
            st.coaCount = Number.parseInt(counts.coa_accounts || 0, 10);
            st.propertiesCount = Number.parseInt(counts.properties || 0, 10);
            st.acceptTerms = !!extRes.data.terms_accepted;
            st.acceptDpa   = !!extRes.data.dpa_accepted;
        }

        // Always start at step 1 — backend step is a hint only.
        st.currentStep = 1;
        st.loaded = true;
    }

    container.innerHTML = this._wizardShell();
    this._wizardBindEvents(container);
    this._wizardRenderStep(container);
};

// ── Wizard Shell (stepper + content area) ──────────────────────────────────
App._wizardShell = function() {
    const st = this.setupWizardState;
    const step = WIZARD_STEPS[st.currentStep - 1];

    return `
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
                const state = s.num < st.currentStep ? 'completed' : s.num === st.currentStep ? 'active' : 'upcoming';
                return `<div class="wizard-step-indicator d-flex align-items-center ${i > 0 ? '' : ''}">
                    ${i > 0 ? `<div class="wizard-step-line ${state === 'upcoming' ? 'bg-secondary bg-opacity-25' : 'bg-success'}" style="width:24px;height:2px;"></div>` : ''}
                    <div class="wizard-step-dot d-flex align-items-center justify-content-center rounded-circle
                        ${state === 'completed' ? 'bg-success text-white' : state === 'active' ? 'border border-2 border-success text-success bg-white' : 'border border-secondary-subtle text-muted bg-light'}"
                        style="width:32px;height:32px;font-size:0.75rem;font-weight:600;cursor:${state !== 'upcoming' ? 'pointer' : 'default'};flex-shrink:0;"
                        data-step="${s.num}" title="${this.sanitizeHTML(s.title)}">
                        ${state === 'completed' ? '<i class="bi bi-check-lg"></i>' : s.num}
                    </div>
                </div>`;
            }).join('')}
        </div>

        <!-- Step Title -->
        <div class="text-center mb-3" id="wizard-step-title">
            <span class="badge bg-success bg-opacity-10 text-success mb-2">Step ${st.currentStep} of ${st.totalSteps}</span>
            <h4 class="fw-semibold mb-1"><i class="bi ${step.icon} me-2"></i>${this.sanitizeHTML(step.title)}</h4>
            <p class="text-muted small mb-0">${this.sanitizeHTML(step.desc)}</p>
        </div>

        <!-- Step Content -->
        <div class="card shadow-sm border-0" id="wizard-card">
            <div class="card-body p-4" id="wizard-step-content">
                <!-- Rendered per step -->
            </div>
        </div>

        <!-- Navigation -->
        <div class="d-flex justify-content-between align-items-center mt-3" id="wizard-nav">
            <div>
                ${st.currentStep > 1
                    ? '<button class="btn btn-outline-secondary" id="wizard-prev"><i class="bi bi-arrow-left me-1"></i>Back</button>'
                    : ''}
            </div>
            <div class="d-flex gap-2">
                ${st.currentStep < st.totalSteps
                    ? `${WIZARD_STEPS[st.currentStep - 1] && !WIZARD_STEPS[st.currentStep - 1].mandatory ? '<button class="btn btn-link text-muted btn-sm" id="wizard-skip-step" type="button">Skip this step</button>' : ''}
                       <button class="btn btn-success" id="wizard-next" type="button">Save &amp; Continue <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></button>`
                    : '<button class="btn btn-success btn-lg px-4" id="wizard-launch" type="button"><i class="bi bi-rocket-takeoff me-2" aria-hidden="true"></i>Launch My HOA System</button>'}
            </div>
        </div>
    </div>`;
};

// ── Render Individual Steps ────────────────────────────────────────────────
App._wizardRenderStep = function(container) {
    const st = this.setupWizardState;
    const content = container.querySelector('#wizard-step-content');
    if (!content) return;

    const handler = WIZARD_STEP_HANDLERS[st.currentStep];
    if (handler && typeof this[handler.render] === 'function') {
        content.innerHTML = this[handler.render]();
    } else {
        content.innerHTML = '<div class="alert alert-warning">Step not available.</div>';
        return;
    }

    // Bind step-specific events after rendering
    if (handler.bind && typeof this[handler.bind] === 'function') {
        this[handler.bind](container);
    }
};

// ── Step 1: HOA Identity ───────────────────────────────────────────────────
App._wizardStep1 = function() {
    const s = this.setupWizardState.settings;
    const name     = this.sanitizeHTML(s.company_name || '');
    const addr     = this.sanitizeHTML(s.hoa_address || '');
    const street   = this.sanitizeHTML(s.hoa_address_street || '');
    const barangay = this.sanitizeHTML(s.hoa_address_barangay || '');
    const city     = this.sanitizeHTML(s.hoa_address_city || '');
    const province = this.sanitizeHTML(s.hoa_address_province || '');
    const zip      = this.sanitizeHTML(s.hoa_address_zip || '');
    const email = this.sanitizeHTML(s.hoa_contact_email || '');
    const phone = this.sanitizeHTML(s.hoa_contact_phone || '');
    const tin = this.sanitizeHTML(s.tin_id || '');
    const dhsud = this.sanitizeHTML(s.dhsud_registration_number || '');
    const fiscalMonth = Number.parseInt(s.hoa_fiscal_year_start_month || '1', 10);
    const tz = this.sanitizeHTML(s.hoa_timezone || 'Asia/Manila');
    const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    const tzOptions = ['Asia/Manila','Asia/Singapore','Asia/Hong_Kong','Asia/Tokyo','UTC'];

    return `
    <div class="alert alert-info small d-flex gap-2" role="alert">
        <i class="bi bi-info-circle-fill flex-shrink-0 mt-1"></i>
        <div>
            <strong>Welcome!</strong> Don't worry if you've never used a homeowners-association management
            system before — we'll guide you through every step. Start with your community's basic
            information; this appears on invoices, official receipts, DHSUD reports, and outgoing emails.
        </div>
    </div>
    <div class="row g-3">
        <div class="col-12">
            <label class="form-label fw-semibold" for="wiz-company-name">HOA / Subdivision Name <span class="text-danger" aria-hidden="true">*</span></label>
            <input type="text" class="form-control form-control-lg" id="wiz-company-name" value="${name}"
                placeholder="e.g. Greenfield Heights HOA" maxlength="200" required aria-required="true">
            <div class="form-text">The official name of your homeowners association as registered with DHSUD.</div>
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="wiz-hoa-address">Complete Address <span class="text-muted small fw-normal">(single line, used on invoices)</span></label>
            <textarea class="form-control" id="wiz-hoa-address" rows="2" maxlength="500"
                placeholder="e.g. Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas">${addr}</textarea>
        </div>
        <div class="col-12">
            <details class="wizard-collapsible">
                <summary class="fw-semibold small text-success">
                    <i class="bi bi-geo-alt me-1"></i>Structured address fields
                    <span class="text-muted fw-normal">(optional — recommended for DHSUD reports)</span>
                </summary>
                <div class="row g-2 mt-2">
                    <div class="col-md-6">
                        <label class="form-label small" for="wiz-addr-street">Street / House No.</label>
                        <input type="text" class="form-control form-control-sm" id="wiz-addr-street" value="${street}" maxlength="200">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="wiz-addr-barangay">Barangay</label>
                        <input type="text" class="form-control form-control-sm" id="wiz-addr-barangay" value="${barangay}" maxlength="100">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small" for="wiz-addr-city">City / Municipality</label>
                        <input type="text" class="form-control form-control-sm" id="wiz-addr-city" value="${city}" maxlength="100">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small" for="wiz-addr-province">Province</label>
                        <input type="text" class="form-control form-control-sm" id="wiz-addr-province" value="${province}" maxlength="100">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small" for="wiz-addr-zip">ZIP</label>
                        <input type="text" class="form-control form-control-sm" id="wiz-addr-zip" value="${zip}" maxlength="20">
                    </div>
                </div>
            </details>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-contact-email">Contact Email <span class="text-danger" aria-hidden="true">*</span></label>
            <input type="email" class="form-control" id="wiz-contact-email" value="${email}"
                placeholder="admin@yourhoa.com" autocomplete="email" required aria-required="true">
            <div class="form-text">Used as the reply-to address for system emails sent to homeowners.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-contact-phone">Contact Phone</label>
            <input type="tel" class="form-control" id="wiz-contact-phone" value="${phone}"
                placeholder="(043) 555-1234" maxlength="50" autocomplete="tel">
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-tin">TIN (Tax Identification Number)</label>
            <input type="text" class="form-control" id="wiz-tin" value="${tin}"
                placeholder="000-000-000-000" maxlength="50">
            <div class="form-text">From the BIR. Appears on your official receipts.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-dhsud">DHSUD Registration Number</label>
            <input type="text" class="form-control" id="wiz-dhsud" value="${dhsud}"
                placeholder="e.g. DHSUD-IV-0001-2024" maxlength="100">
            <div class="form-text">From your Certificate of Registration. Optional but required for DHSUD report filings.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-fiscal-month">Fiscal Year Starts In</label>
            <select class="form-select" id="wiz-fiscal-month">
                ${months.map((m, i) => `<option value="${i+1}" ${fiscalMonth === i+1 ? 'selected' : ''}>${m}</option>`).join('')}
            </select>
            <div class="form-text">Most Philippine HOAs use January (calendar year). Fiscal year-end reports group transactions starting from this month.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-timezone">Timezone</label>
            <select class="form-select" id="wiz-timezone">
                ${tzOptions.map(t => `<option value="${t}" ${tz === t ? 'selected' : ''}>${t}</option>`).join('')}
            </select>
            <div class="form-text">Timestamps on receipts, audit logs, and reminders use this timezone.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-logo">HOA Logo</label>
            <input type="file" class="form-control" id="wiz-logo" accept="image/jpeg,image/png,image/gif,image/webp">
            <div class="form-text">JPG, PNG, GIF, or WEBP. Used on invoices, statements, and emails.</div>
        </div>
    </div>`;
};

// ── Step 2: Monthly Dues & Billing ─────────────────────────────────────────
App._wizardStep2 = function() {
    const s = this.setupWizardState.settings;
    const mode = s.dues_billing_mode || 'per_sqm';
    const perSqm = s.pesos_per_sqm || '8.00';
    const flatRate = s.flat_rate_amount || '0.00';
    const cutoff = s.soa_cutoff_day || '17';
    const genMode = s.esoa_generation_mode || 'generate_only';
    const now = new Date();
    const billingStartMonth = Number.parseInt(s.hoa_billing_start_month || (now.getMonth() + 1), 10);
    const billingStartYear  = Number.parseInt(s.hoa_billing_start_year  || now.getFullYear(), 10);
    const delinqThreshold   = Number.parseInt(s.delinquency_unpaid_months_threshold || '4', 10);
    const months = ['January','February','March','April','May','June','July','August','September','October','November','December'];

    return `
    <div class="alert alert-warning alert-dismissible fade show small" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-1"></i>
        <strong>Set your HOA billing start date first — before adding properties.</strong>
        Monthly dues will never be generated earlier than this date for any lot, regardless of when homeowners accepted.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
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
                All billing histories and delinquency records trace back to this date.
                Per <strong>RA 9904 (Magna Carta of Homeowners)</strong>, dues must only be charged from the formally established date of your association\'s operations.
            </p>
            <div class="row g-3 align-items-end">
                <div class="col-md-5">
                    <label class="form-label fw-semibold" for="wiz-hoa-start-month">Starting Month</label>
                    <select class="form-select" id="wiz-hoa-start-month">
                        ${months.map((m, i) => `<option value="${i+1}" ${billingStartMonth === i+1 ? 'selected' : ''}>${m}</option>`).join('')}
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="wiz-hoa-start-year">Year</label>
                    <input type="number" class="form-control" id="wiz-hoa-start-year" value="${billingStartYear}" min="2000" max="2100" placeholder="e.g. 2024">
                </div>
                <div class="col-md-3">
                    <div class="small text-muted pt-2">
                        <i class="bi bi-info-circle me-1"></i>You can always update this in Settings.
                    </div>
                </div>
            </div>
            <div class="mt-3 p-2 rounded" style="background:#f0fdf4;border:1px solid #bbf7d0">
                <small><i class="bi bi-lightbulb me-1 text-success"></i>
                <strong>Billing floor rule:</strong> When you add a property with an acceptance date <em>older</em> than this start date, the system will begin billing from <strong>this HOA start month</strong>, not from the acceptance date.</small>
            </div>
        </div>
    </div>

    <div class="alert alert-info alert-dismissible fade show small" role="alert">
        <i class="bi bi-lightbulb me-1"></i> Configure how monthly dues are calculated and when billing runs. You can always change this later in Settings.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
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
                                <p class="text-muted small mb-0">Dues = lot area &times; rate per sqm. Larger lots pay more.</p>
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
                                <p class="text-muted small mb-0">Everyone pays the same fixed amount regardless of lot size.</p>
                            </div>
                        </label>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-6" id="wiz-sqm-rate-group" style="${mode === 'per_sqm' ? '' : 'display:none'}">
            <label class="form-label fw-semibold" for="wiz-per-sqm">Rate per Square Meter (&#8369;)</label>
            <div class="input-group">
                <span class="input-group-text">&#8369;</span>
                <input type="number" class="form-control" id="wiz-per-sqm" value="${this.sanitizeHTML(perSqm)}" min="0" step="0.01">
            </div>
            <div class="form-text">Example: &#8369;8/sqm &times; 100sqm lot = &#8369;800/month</div>
        </div>
        <div class="col-md-6" id="wiz-flat-rate-group" style="${mode === 'flat_rate' ? '' : 'display:none'}">
            <label class="form-label fw-semibold" for="wiz-flat-rate">Monthly Amount (&#8369;)</label>
            <div class="input-group">
                <span class="input-group-text">&#8369;</span>
                <input type="number" class="form-control" id="wiz-flat-rate" value="${this.sanitizeHTML(flatRate)}" min="0" step="0.01">
            </div>
        </div>
    </div>

    <hr>
    <h6 class="fw-semibold mb-3"><i class="bi bi-calendar-event me-2 text-success"></i>Billing Cutoff & Generation</h6>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-cutoff-day">Billing Cutoff Day</label>
            <select class="form-select" id="wiz-cutoff-day">
                ${Array.from({length: 28}, (_, i) => i + 1).map(d =>
                    `<option value="${d}" ${Number.parseInt(cutoff, 10) === d ? 'selected' : ''}>${d}${d === 1 ? 'st' : d === 2 ? 'nd' : d === 3 ? 'rd' : 'th'} of the month</option>`
                ).join('')}
            </select>
            <div class="form-text">The day each month when the system generates billing statements.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-gen-mode">SOA Generation Mode</label>
            <select class="form-select" id="wiz-gen-mode">
                <option value="automatic" ${genMode === 'automatic' ? 'selected' : ''}>Automatic — generate &amp; email SOAs</option>
                <option value="generate_only" ${genMode === 'generate_only' ? 'selected' : ''}>Generate Only — create but don't email</option>
                <option value="manual" ${genMode === 'manual' ? 'selected' : ''}>Manual — I'll generate them myself</option>
            </select>
            <div class="form-text">Recommended: "Generate Only" until you've set up email.</div>
        </div>
    </div>

    <hr>
    <h6 class="fw-semibold mb-3"><i class="bi bi-shield-exclamation me-2 text-danger"></i>Delinquency Policy <small class="text-muted fw-normal">(RA 9904 compliant)</small></h6>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-delinq-threshold">Delinquency Threshold (Unpaid Months)</label>
            <div class="input-group">
                <input type="number" class="form-control" id="wiz-delinq-threshold" value="${delinqThreshold}" min="1" max="24">
                <span class="input-group-text">months</span>
            </div>
            <div class="form-text">A homeowner is flagged <em>Delinquent</em> when they have this many or more consecutive unpaid months AND a positive outstanding balance. Common range: 3–6 months.</div>
        </div>
        <div class="col-md-6">
            <div class="p-3 rounded" style="background:#fef2f2;border:1px solid #fecaca;font-size:0.82rem">
                <strong><i class="bi bi-file-earmark-text me-1 text-danger"></i>RA 9904 Reference</strong><br>
                The Magna Carta of Homeowners (Republic Act 9904) requires that delinquency policies be clearly defined in your HOA by-laws and enforced consistently. Setting a threshold here ensures the system follows your HOA\'s approved rules — not arbitrary cutoffs.
                <a href="https://www.officialgazette.gov.ph/2010/01/07/republic-act-no-9904/" target="_blank" rel="noopener" class="d-block mt-1">Read RA 9904 →</a>
            </div>
        </div>
    </div>`;
};

// ── Step 3: Penalties & Late Fees ──────────────────────────────────────────
App._wizardStep3 = function() {
    const s = this.setupWizardState.settings;
    const enabled = s.penalty_enabled === '1';
    const type = s.penalty_type || 'percentage';
    const rate = s.penalty_rate || '2.00';
    const grace = s.penalty_grace_days || '30';
    const cap = s.penalty_cap_pct || '0';
    const autoLate = s.auto_calculate_late_fees !== '0'; // default true
    const latePct = s.late_fee_percentage || '5';
    const lateCap = s.late_fee_cap_days || '90';

    return `
    <div class="alert alert-info alert-dismissible fade show small" role="alert">
        <i class="bi bi-lightbulb me-1"></i> Decide if and how your HOA penalizes late payments. Many HOAs start with penalties disabled and enable them after notifying homeowners.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>

    <div class="mb-4">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="wiz-penalty-enabled" ${enabled ? 'checked' : ''}>
            <label class="form-check-label fw-semibold" for="wiz-penalty-enabled">Enable Penalty System</label>
        </div>
        <div class="form-text">When enabled, the system automatically adds penalties to overdue accounts.</div>
    </div>

    <div id="wiz-penalty-details" style="${enabled ? '' : 'display:none'}">
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-penalty-type">Penalty Type</label>
                <select class="form-select" id="wiz-penalty-type">
                    <option value="percentage" ${type === 'percentage' ? 'selected' : ''}>Percentage of balance</option>
                    <option value="fixed" ${type === 'fixed' ? 'selected' : ''}>Fixed amount</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-penalty-rate">Penalty Rate</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="wiz-penalty-rate" value="${this.sanitizeHTML(rate)}" min="0" max="100" step="0.01">
                    <span class="input-group-text" id="wiz-penalty-suffix">${type === 'percentage' ? '%' : '&#8369;'}</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-grace-days">Grace Period (days)</label>
                <input type="number" class="form-control" id="wiz-grace-days" value="${this.sanitizeHTML(grace)}" min="0" max="365">
                <div class="form-text">Days after due date before penalty kicks in.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold" for="wiz-penalty-cap">Penalty Cap (%)</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="wiz-penalty-cap" value="${this.sanitizeHTML(cap)}" min="0" max="100" step="0.01">
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">Maximum penalty as % of original amount. 0 = no cap.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold" for="wiz-penalty-effective">Penalty Effective Date</label>
                <input type="date" class="form-control" id="wiz-penalty-effective" value="${this.sanitizeHTML(s.penalty_effective_date || '')}">
                <div class="form-text">Penalties only apply to invoices dated on or after this date. Leave blank to apply going forward from today.</div>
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
                <label class="form-label fw-semibold" for="wiz-late-pct">Late Fee Percentage</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="wiz-late-pct" value="${this.sanitizeHTML(latePct)}" min="0" max="100" step="0.01">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold" for="wiz-late-cap">Late Fee Cap (days)</label>
                <input type="number" class="form-control" id="wiz-late-cap" value="${this.sanitizeHTML(lateCap)}" min="0" max="365">
                <div class="form-text">Stop accruing late fees after this many days.</div>
            </div>
        </div>
    </div>`;
};

// ── Step 4: Payment Reminders ──────────────────────────────────────────────
App._wizardStep4 = function() {
    const s = this.setupWizardState.settings;
    const enabled = s.overdue_reminder_enabled === '1';
    const day = s.overdue_reminder_day || '14';
    const freq = s.overdue_reminder_frequency || 'monthly';
    const collection = s.enable_collection_tracking !== '0';

    return `
    <div class="alert alert-info alert-dismissible fade show small" role="alert">
        <i class="bi bi-lightbulb me-1"></i> Automated reminders help reduce delinquencies. Homeowners receive email notices when their payments are overdue.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>

    <div class="mb-4">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" id="wiz-reminder-enabled" ${enabled ? 'checked' : ''}>
            <label class="form-check-label fw-semibold" for="wiz-reminder-enabled">Enable Overdue Payment Reminders</label>
        </div>
        <div class="form-text">The system will automatically send email reminders to homeowners with overdue balances.</div>
    </div>

    <div id="wiz-reminder-details" style="${enabled ? '' : 'display:none'}">
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-due-day-offset">Days Until Invoice is Due</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="wiz-due-day-offset" value="${this.sanitizeHTML(s.dues_due_day_offset || '15')}" min="0" max="60">
                    <span class="input-group-text">days</span>
                </div>
                <div class="form-text">After an invoice is generated, homeowners have this many days to pay before it counts as overdue. Common: 15.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-reminder-day">Send Reminder On</label>
                <select class="form-select" id="wiz-reminder-day">
                    ${Array.from({length: 28}, (_, i) => i + 1).map(d =>
                        `<option value="${d}" ${Number.parseInt(day, 10) === d ? 'selected' : ''}>${d}${d === 1 ? 'st' : d === 2 ? 'nd' : d === 3 ? 'rd' : 'th'} of each month</option>`
                    ).join('')}
                </select>
                <div class="form-text">Reminders are sent on this day every month.</div>
            </div>
            <div class="col-md-4">
                <label class="form-label fw-semibold" for="wiz-reminder-freq">Reminder Frequency</label>
                <select class="form-select" id="wiz-reminder-freq">
                    <option value="weekly" ${freq === 'weekly' ? 'selected' : ''}>Weekly</option>
                    <option value="biweekly" ${freq === 'biweekly' ? 'selected' : ''}>Every 2 Weeks</option>
                    <option value="monthly" ${freq === 'monthly' ? 'selected' : ''}>Monthly (recommended)</option>
                </select>
                <div class="form-text">How often overdue reminders are sent after the initial notice.</div>
            </div>
        </div>
    </div>

    <hr class="my-4">
    <h6 class="fw-semibold mb-3"><i class="bi bi-clipboard-check me-2 text-success"></i>Collection Tracking</h6>
    <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" id="wiz-collection-tracking" ${collection ? 'checked' : ''}>
        <label class="form-check-label fw-semibold" for="wiz-collection-tracking">Enable Collection Tracking</label>
    </div>
    <div class="form-text">Track which delinquent accounts have been contacted and their status (e.g. reminder sent, promised payment, payment plan arranged).</div>`;
};

// ── Step 5: Email / SMTP Setup ─────────────────────────────────────────────
App._wizardStep5 = function() {
    const s = this.setupWizardState.settings;
    const host = this.sanitizeHTML(s.smtp_host || '');
    const port = s.smtp_port || '587';
    const secure = s.smtp_secure || 'tls';
    const user = this.sanitizeHTML(s.smtp_user || '');
    const isPlaceholder = !host || host === 'smtp.example.com';
    // Password is masked from backend — show placeholder indicator
    const hasPass = s.smtp_pass && s.smtp_pass !== 'demo_placeholder' && s.smtp_pass !== '';

    // Detect provider preset
    let detectedProvider = 'custom';
    if (host.includes('gmail')) detectedProvider = 'gmail';
    else if (host.includes('outlook') || host.includes('hotmail')) detectedProvider = 'outlook';
    else if (host.includes('yahoo')) detectedProvider = 'yahoo';
    else if (host.includes('zoho')) detectedProvider = 'zoho';

    return `
    <div class="alert alert-warning alert-dismissible fade show small" role="alert">
        <i class="bi bi-info-circle me-1"></i> <strong>Email is required</strong> for sending SOA statements, payment reminders, and password resets. If you don't have a dedicated HOA email, we recommend creating a free Gmail account.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>

    <h6 class="fw-semibold mb-3">Quick Setup — Choose Your Email Provider</h6>
    <div class="d-flex gap-2 flex-wrap mb-3">
        ${Object.entries(SMTP_PRESETS).map(([key, preset]) => `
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
            <label class="form-label fw-semibold" for="wiz-smtp-host">SMTP Host <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="wiz-smtp-host" value="${isPlaceholder ? '' : host}" placeholder="smtp.gmail.com">
        </div>
        <div class="col-md-3">
            <label class="form-label fw-semibold" for="wiz-smtp-port">Port</label>
            <input type="number" class="form-control" id="wiz-smtp-port" value="${port}" min="1" max="65535">
        </div>
        <div class="col-md-3">
            <label class="form-label fw-semibold" for="wiz-smtp-secure">Security</label>
            <select class="form-select" id="wiz-smtp-secure">
                <option value="tls" ${secure === 'tls' ? 'selected' : ''}>TLS (recommended)</option>
                <option value="ssl" ${secure === 'ssl' ? 'selected' : ''}>SSL</option>
                <option value="none" ${secure === 'none' ? 'selected' : ''}>None</option>
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-smtp-user">Email / Username <span class="text-danger">*</span></label>
            <input type="email" class="form-control" id="wiz-smtp-user" value="${user === 'greenfieldhoa@example.com' ? '' : user}" placeholder="yourhoa@gmail.com">
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-smtp-pass">Password / App Password <span class="text-danger" aria-hidden="true">*</span></label>
            <div class="input-group">
                <input type="password" class="form-control" id="wiz-smtp-pass" value="" placeholder="${hasPass ? '(saved — enter new to change)' : 'Enter your email password'}" autocomplete="new-password">
                <button class="btn btn-outline-secondary" type="button" id="wiz-smtp-toggle-pass" aria-label="Show or hide password" title="Show / hide password">
                    <i class="bi bi-eye" aria-hidden="true"></i>
                </button>
            </div>
            <div class="form-text">For Gmail: use an <strong>App Password</strong>, not your regular password.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-smtp-from-name">"From" Display Name</label>
            <input type="text" class="form-control" id="wiz-smtp-from-name" value="${this.sanitizeHTML(s.smtp_from_name || s.company_name || '')}" maxlength="100" placeholder="e.g. Greenfield Heights HOA">
            <div class="form-text">The friendly name homeowners will see in their inbox.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-smtp-reply-to">Reply-To Address</label>
            <input type="email" class="form-control" id="wiz-smtp-reply-to" value="${this.sanitizeHTML(s.smtp_reply_to || s.hoa_contact_email || '')}" maxlength="255" placeholder="replies@yourhoa.com" autocomplete="email">
            <div class="form-text">When a homeowner replies, the message goes here. Defaults to your HOA contact email.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-reminder-language">Reminder / SOA Language</label>
            <select class="form-select" id="wiz-reminder-language">
                <option value="en" ${(s.reminder_language || 'en') === 'en' ? 'selected' : ''}>English</option>
                <option value="fil" ${s.reminder_language === 'fil' ? 'selected' : ''}>Filipino (Tagalog)</option>
            </select>
            <div class="form-text">Language used in automated emails (SOA notices, reminders, receipts).</div>
        </div>
    </div>

    <hr class="my-3">
    <div class="d-flex align-items-center gap-3 flex-wrap">
        <button class="btn btn-outline-success" id="wiz-smtp-test-conn">
            <i class="bi bi-plug me-1"></i>Test Connection
        </button>
        <div class="d-flex align-items-center gap-2 flex-grow-1">
            <input type="email" class="form-control form-control-sm" id="wiz-smtp-test-email" placeholder="Send test email to..." style="max-width:260px;">
            <button class="btn btn-outline-primary btn-sm" id="wiz-smtp-test-send">
                <i class="bi bi-send me-1"></i>Send Test
            </button>
        </div>
        <div id="wiz-smtp-test-result" class="small"></div>
    </div>`;
};

// ── Step 6: Modules & Features ─────────────────────────────────────────────
App._wizardStep6 = function() {
    const s = this.setupWizardState.settings;

    // ── Module definitions — mirrors MODULES in admin_tools.js ──────────
    const modules = [
        // Core
        { key: 'module_properties_enabled', icon: 'bi-houses', label: 'Properties & Owners', desc: 'Manage lots, blocks, owners, and property details', default: true, required: true, group: 'Core' },

        // Financials
        { key: 'module_payments_enabled',       icon: 'bi-credit-card',            label: 'Payments',       desc: 'Record and manage HOA payments and receipts',   default: true, group: 'Financials' },
        { key: 'module_payment_proofs_enabled', icon: 'bi-camera',                 label: 'Payment Proofs', desc: 'Upload and verify proof-of-payment images',     default: true, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },
        { key: 'module_expenses_enabled',       icon: 'bi-wallet2',                label: 'Expenses',       desc: 'Track HOA expenses and disbursements',           default: true, group: 'Financials' },
        { key: 'module_budget_enabled',         icon: 'bi-clipboard-data',         label: 'Budget',         desc: 'Plan and track budgets by category',             default: true, group: 'Financials' },
        { key: 'module_refunds_enabled',        icon: 'bi-arrow-counterclockwise', label: 'Bond Refunds',   desc: 'Process construction bond refund requests',      default: false, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },
        { key: 'module_invoices_enabled',       icon: 'bi-receipt',                label: 'Invoices',       desc: 'Create and send invoices for fees and services', default: true, group: 'Financials', requires: 'module_payments_enabled', requiresLabel: 'Payments' },

        // Accounting
        { key: 'module_chart_of_accounts_enabled',  icon: 'bi-journal-text',         label: 'Chart of Accounts',  desc: 'Double-entry accounting with ledger and journals', default: true, group: 'Accounting' },
        { key: 'module_journal_entries_enabled',     icon: 'bi-pencil-square',        label: 'Journal Entries',    desc: 'Manual accounting entries and adjustments',        default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
        { key: 'module_fund_transfers_enabled',      icon: 'bi-arrow-left-right',     label: 'Fund Transfers',     desc: 'Transfer funds between accounts',                  default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
        { key: 'module_transaction_history_enabled', icon: 'bi-list-columns-reverse', label: 'General Ledger',     desc: 'View all transactions across accounts',            default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },
        { key: 'module_financial_reports_enabled',   icon: 'bi-bar-chart-line',       label: 'Financial Reports',  desc: 'Balance sheet, P&L, and cash flow statements',     default: true, group: 'Accounting', requires: 'module_chart_of_accounts_enabled', requiresLabel: 'Chart of Accounts' },

        // Community
        { key: 'module_announcements_enabled',         icon: 'bi-megaphone',           label: 'Announcements',        desc: 'Post community announcements with email blast',    default: true, group: 'Community' },
        { key: 'module_events_enabled',                icon: 'bi-calendar-event',      label: 'Events',               desc: 'Community events calendar',                         default: true, group: 'Community' },
        { key: 'module_violations_enabled',            icon: 'bi-exclamation-octagon', label: 'Violations & Fines',   desc: 'Track rule violations and issue fines',             default: true, group: 'Community' },
        { key: 'module_stickers_enabled',              icon: 'bi-car-front',           label: 'Car Stickers',         desc: 'Vehicle registration and sticker management',       default: true, group: 'Community' },
        { key: 'module_concerns_enabled',              icon: 'bi-chat-dots',           label: 'Concerns / Tickets',   desc: 'Resident complaints and request tracking',          default: true, group: 'Community' },
        { key: 'module_communications_enabled',        icon: 'bi-envelope-paper',      label: 'Communications',       desc: 'Email templates, bulk messaging, letter templates', default: true, group: 'Community' },
        { key: 'module_owners_enabled',                icon: 'bi-people',              label: 'Homeowners',           desc: 'Manage homeowner records and contact details',      default: true, group: 'Community', requires: 'module_properties_enabled', requiresLabel: 'Properties' },
        { key: 'module_tenants_enabled',               icon: 'bi-person-lines-fill',   label: 'Tenants',              desc: 'Track tenants and rental occupants per property',   default: false, group: 'Community', requires: 'module_properties_enabled', requiresLabel: 'Properties' },
        { key: 'module_construction_permits_enabled',  icon: 'bi-tools',               label: 'Construction Permits', desc: 'Manage renovation/construction bond approvals',     default: false, group: 'Community' },
        { key: 'module_property_transfer_enabled',     icon: 'bi-arrow-left-right',    label: 'Property Transfer',    desc: 'Transfer ownership between homeowners',             default: false, group: 'Community' },
        { key: 'module_neighborhood_map_enabled',      icon: 'bi-map',                 label: 'Neighborhood Map',     desc: 'Interactive community map with lot locations',      default: false, group: 'Community' },

        // Assets & Facilities
        { key: 'module_inventory_enabled',   icon: 'bi-box-seam',       label: 'Inventory',            desc: 'Track HOA equipment and supplies',              default: false, group: 'Assets & Facilities' },
        { key: 'module_rentals_enabled',     icon: 'bi-tag',            label: 'Equipment Rentals',    desc: 'Rent equipment and items to homeowners',        default: false, group: 'Assets & Facilities', requires: 'module_inventory_enabled', requiresLabel: 'Inventory' },
        { key: 'module_bookings_enabled',    icon: 'bi-calendar-check', label: 'Facility Booking',     desc: 'Reserve clubhouses, pools, courts, and venues', default: true,  group: 'Assets & Facilities' },
        { key: 'module_facilities_enabled',  icon: 'bi-buildings',      label: 'Facility Management',  desc: 'Manage community facilities and amenities',     default: true,  group: 'Assets & Facilities' },
        { key: 'module_maintenance_enabled', icon: 'bi-wrench',         label: 'Maintenance Requests', desc: 'Track maintenance requests and work orders',    default: true,  group: 'Assets & Facilities' },
        { key: 'module_gate_passes_enabled', icon: 'bi-qr-code',       label: 'Gate Passes',          desc: 'Issue and scan visitor gate passes with QR',    default: true,  group: 'Assets & Facilities' },

        // Financials (additional)
        { key: 'module_products_services_enabled', icon: 'bi-tags',       label: 'Products & Services', desc: 'Manage billing items and service catalog',    default: true,  group: 'Financials' },
        { key: 'module_discount_rules_enabled',    icon: 'bi-percent',    label: 'Discounts',           desc: 'Define discount rules for payments',           default: false, group: 'Financials' },
        { key: 'module_dues_matrix_enabled',       icon: 'bi-grid-3x3',  label: 'Dues Matrix',         desc: 'Configure dues rates per lot type and area',   default: true,  group: 'Financials' },

        // Compliance
        { key: 'module_dhsud_reports_enabled',     icon: 'bi-file-earmark-bar-graph', label: 'DHSUD Reports', desc: 'Generate DHSUD regulatory compliance reports', default: false, group: 'Compliance' },
    ];

    const features = [
        { key: 'enable_membership_fee',       icon: 'bi-person-badge',      label: 'Membership Fee',  desc: 'Charge a one-time membership fee per owner (per sqm)', default: true },
        { key: 'enable_fine_management',      icon: 'bi-currency-exchange', label: 'Fine Management', desc: 'Manage and track violation fines and payments',        default: true },
        { key: 'enable_tenant_tracking',      icon: 'bi-people',            label: 'Tenant Tracking', desc: 'Track renters and non-owner occupants',                default: true },
    ];

    const groupIcons = {
        'Core': 'bi-shield-check', 'Financials': 'bi-cash-stack', 'Accounting': 'bi-calculator',
        'Community': 'bi-people', 'Assets & Facilities': 'bi-building-gear',
    };

    // Build grouped HTML
    const grouped = {};
    modules.forEach(m => { (grouped[m.group] = grouped[m.group] || []).push(m); });

    const groupsHtml = Object.entries(grouped).map(([group, mods]) => {
        const modsHtml = mods.map(m => {
            const checked = s[m.key] !== undefined ? s[m.key] === '1' : m.default;
            const parentChecked = m.requires ? (s[m.requires] !== undefined ? s[m.requires] === '1' : (modules.find(p => p.key === m.requires)?.default ?? true)) : true;
            const effectiveChecked = checked && parentChecked;
            const isLocked = m.required || (!parentChecked && m.requires);

            let badge = '';
            if (m.required) {
                badge = ' <span class="badge bg-success-subtle text-success">Required</span>';
            } else if (m.requires && !parentChecked) {
                badge = ` <span class="text-danger" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> Enable <strong>${this.sanitizeHTML(m.requiresLabel)}</strong> first</span>`;
            } else if (m.requires) {
                badge = ` <span class="text-muted" style="font-size:0.68rem;"><i class="bi bi-link-45deg"></i> ${this.sanitizeHTML(m.requiresLabel)}</span>`;
            }

            return `
            <div class="col-md-6">
                <div class="card h-100 ${effectiveChecked ? 'border-success' : ''} ${m.required ? 'bg-success bg-opacity-10' : ''} ${isLocked && !m.required ? 'opacity-50' : ''}">
                    <div class="card-body py-2 px-3 d-flex align-items-center gap-3">
                        <div class="form-check form-switch mb-0">
                            <input class="form-check-input wiz-module-toggle" type="checkbox" id="wiz-${m.key}"
                                data-key="${m.key}" data-requires="${m.requires || ''}" ${effectiveChecked ? 'checked' : ''} ${isLocked ? 'disabled' : ''}>
                        </div>
                        <div class="flex-grow-1">
                            <div class="fw-semibold small"><i class="bi ${m.icon} me-1 text-success"></i>${this.sanitizeHTML(m.label)}${badge}</div>
                            <div class="text-muted" style="font-size:0.75rem;">${this.sanitizeHTML(m.desc)}</div>
                        </div>
                    </div>
                </div>
            </div>`;
        }).join('');

        return `
        <h6 class="fw-semibold mb-2 mt-3"><i class="bi ${groupIcons[group] || 'bi-folder'} me-2 text-success"></i>${group}</h6>
        <div class="row g-2 mb-2">${modsHtml}</div>`;
    }).join('');

    return `
    <div class="alert alert-info alert-dismissible fade show small" role="alert">
        <i class="bi bi-lightbulb me-1"></i> Enable only the modules you need now. You can turn others on anytime from <strong>Administration &rarr; Module Management</strong>.
        <br><span class="badge bg-success-subtle text-success mt-1">Required</span> = always enabled &nbsp;
        <i class="bi bi-link-45deg"></i> = depends on another module
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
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
                            <input class="form-check-input wiz-feature-toggle" type="checkbox" id="wiz-${f.key}"
                                data-key="${f.key}" ${checked ? 'checked' : ''}>
                        </div>
                        <div class="flex-grow-1">
                            <div class="fw-semibold small"><i class="bi ${f.icon} me-1 text-success"></i>${this.sanitizeHTML(f.label)}</div>
                            <div class="text-muted" style="font-size:0.75rem;">${this.sanitizeHTML(f.desc)}</div>
                        </div>
                    </div>
                </div>
            </div>`;
        }).join('')}
    </div>

    <div class="text-end mt-3">
        <button class="btn btn-sm btn-outline-success me-1" id="wiz-enable-all" type="button">Enable All</button>
        <button class="btn btn-sm btn-outline-secondary" id="wiz-disable-all" type="button">Disable Optional</button>
    </div>

    <hr class="my-4">
    <div class="card border-success-subtle bg-success bg-opacity-10">
        <div class="card-body d-flex flex-column flex-md-row align-items-md-center gap-3">
            <div class="flex-shrink-0">
                <i class="bi bi-journal-text text-success" style="font-size:2rem"></i>
            </div>
            <div class="flex-grow-1">
                <h6 class="fw-semibold mb-1">Seed Starter Chart of Accounts</h6>
                <p class="small text-muted mb-0">
                    Adds 25 ready-made accounts (Cash, Reserve Fund, Dues Revenue, Maintenance, Utilities, etc.)
                    aligned with <strong>RA 9904</strong> and standard HOA bookkeeping. Safe to run more than once —
                    only missing accounts are added.
                    Currently in your books: <strong id="wiz-coa-count-display">${this.setupWizardState.coaCount}</strong> accounts.
                </p>
            </div>
            <div class="flex-shrink-0">
                <button class="btn btn-success" id="wiz-seed-coa" type="button">
                    <i class="bi bi-plus-circle me-1"></i>Seed Accounts
                </button>
            </div>
        </div>
        <div id="wiz-coa-result" class="px-3 pb-3" aria-live="polite"></div>
    </div>`;
};

// ── Step 7: Review & Launch ────────────────────────────────────────────────
App._wizardStep7 = function() {
    const s = this.setupWizardState.settings;
    const mode = s.dues_billing_mode || 'per_sqm';
    const penaltyEnabled = s.penalty_enabled === '1';
    const reminderEnabled = s.overdue_reminder_enabled === '1';
    const smtpConfigured = s.smtp_host && s.smtp_host !== 'smtp.example.com' && s.smtp_host !== '';

    // Count enabled modules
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
                        <tr><td class="text-muted" style="width:40%">Name</td><td class="fw-medium">${this.sanitizeHTML(s.company_name || '—')}</td></tr>
                        <tr><td class="text-muted">Email</td><td>${this.sanitizeHTML(s.hoa_contact_email || '—')}</td></tr>
                        <tr><td class="text-muted">Phone</td><td>${this.sanitizeHTML(s.hoa_contact_phone || '—')}</td></tr>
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
                        <tr><td class="text-muted">Rate</td><td>${mode === 'per_sqm' ? '&#8369;' + this.sanitizeHTML(s.pesos_per_sqm || '8.00') + '/sqm' : '&#8369;' + this.sanitizeHTML(s.flat_rate_amount || '0.00') + '/month'}</td></tr>
                        <tr><td class="text-muted">Cutoff</td><td>${this.sanitizeHTML(s.soa_cutoff_day || '17')}${Number.parseInt(s.soa_cutoff_day, 10) === 1 ? 'st' : Number.parseInt(s.soa_cutoff_day, 10) === 2 ? 'nd' : Number.parseInt(s.soa_cutoff_day, 10) === 3 ? 'rd' : 'th'} of the month</td></tr>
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
                            <tr><td class="text-muted">Rate</td><td>${this.sanitizeHTML(s.penalty_rate || '2')}${s.penalty_type === 'fixed' ? ' (fixed)' : '%'}</td></tr>
                            <tr><td class="text-muted">Grace</td><td>${this.sanitizeHTML(s.penalty_grace_days || '30')} days</td></tr>
                        </table>`
                        : '<p class="text-muted small mb-0"><span class="badge bg-secondary">Disabled</span> No penalties will be applied.</p>'}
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
                            <tr><td class="text-muted">Day</td><td>${this.sanitizeHTML(s.overdue_reminder_day || '14')}${Number.parseInt(s.overdue_reminder_day, 10) === 1 ? 'st' : Number.parseInt(s.overdue_reminder_day, 10) === 2 ? 'nd' : Number.parseInt(s.overdue_reminder_day, 10) === 3 ? 'rd' : 'th'} of month</td></tr>
                            <tr><td class="text-muted">Frequency</td><td>${this.sanitizeHTML(s.overdue_reminder_frequency || 'monthly')}</td></tr>
                        </table>`
                        : '<p class="text-muted small mb-0"><span class="badge bg-secondary">Disabled</span> No automatic reminders.</p>'}
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card h-100 border-0 ${smtpConfigured ? 'bg-light' : 'bg-warning bg-opacity-10 border-warning'}">
                <div class="card-body">
                    <h6 class="fw-semibold ${smtpConfigured ? 'text-success' : 'text-warning'}"><i class="bi bi-envelope-at me-1"></i>Email</h6>
                    ${smtpConfigured
                        ? `<table class="table table-sm table-borderless mb-0 small">
                            <tr><td class="text-muted" style="width:40%">Server</td><td>${this.sanitizeHTML(s.smtp_host)}</td></tr>
                            <tr><td class="text-muted">From</td><td>${this.sanitizeHTML(s.smtp_user)}</td></tr>
                        </table>`
                        : '<p class="text-muted small mb-0"><span class="badge bg-warning text-dark">Not configured</span> Email features won\'t work until SMTP is set up. You can do this later in Settings.</p>'}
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

    <div class="alert alert-success mt-4 mb-3 text-center">
        <i class="bi bi-rocket-takeoff me-2"></i>
        <strong>Almost ready!</strong> Please confirm the legal acknowledgements below, then click
        <strong>"Launch My HOA System"</strong> to complete setup.
    </div>

    <div class="card border-warning-subtle">
        <div class="card-body">
            <h6 class="fw-semibold mb-3"><i class="bi bi-shield-check me-2 text-warning"></i>Final Acknowledgements</h6>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="wiz-accept-terms" ${this.setupWizardState.acceptTerms ? 'checked' : ''}>
                <label class="form-check-label small" for="wiz-accept-terms">
                    I confirm that the operating board has reviewed and accepted the
                    <a href="https://hoaph.site/terms.html" target="_blank" rel="noopener">Terms of Service</a>
                    on behalf of our homeowners association.
                </label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="wiz-accept-dpa" ${this.setupWizardState.acceptDpa ? 'checked' : ''}>
                <label class="form-check-label small" for="wiz-accept-dpa">
                    I acknowledge that under <strong>RA 10173 (Data Privacy Act of 2012)</strong>,
                    our HOA is the <strong>Personal Information Controller</strong> for homeowner
                    data we upload, and we will handle it in accordance with the
                    <a href="https://hoaph.site/privacy.html" target="_blank" rel="noopener">Privacy Policy</a>.
                </label>
            </div>
        </div>
    </div>`;
};

// ── Collect Step Data ──────────────────────────────────────────────────────
App._wizardCollectStepData = function(step) {
    const handler = WIZARD_STEP_HANDLERS[step];
    if (handler && handler.collect && typeof this[handler.collect] === 'function') {
        return this[handler.collect]();
    }
    // Steps 2 (officers), 3 (team), 9 (properties), 10 (review) save inline
    // through their own dedicated endpoints rather than save_setup_wizard.
    return {};
};

App._wizardCollectStep1 = function() {
    const data = {};
    data.company_name              = document.getElementById('wiz-company-name')?.value?.trim() || '';
    data.hoa_address               = document.getElementById('wiz-hoa-address')?.value?.trim() || '';
    data.hoa_address_street        = document.getElementById('wiz-addr-street')?.value?.trim() || '';
    data.hoa_address_barangay      = document.getElementById('wiz-addr-barangay')?.value?.trim() || '';
    data.hoa_address_city          = document.getElementById('wiz-addr-city')?.value?.trim() || '';
    data.hoa_address_province      = document.getElementById('wiz-addr-province')?.value?.trim() || '';
    data.hoa_address_zip           = document.getElementById('wiz-addr-zip')?.value?.trim() || '';
    data.hoa_contact_email         = document.getElementById('wiz-contact-email')?.value?.trim() || '';
    data.hoa_contact_phone         = document.getElementById('wiz-contact-phone')?.value?.trim() || '';
    data.tin_id                    = document.getElementById('wiz-tin')?.value?.trim() || '';
    data.dhsud_registration_number = document.getElementById('wiz-dhsud')?.value?.trim() || '';
    data.hoa_fiscal_year_start_month = document.getElementById('wiz-fiscal-month')?.value || '1';
    data.hoa_timezone              = document.getElementById('wiz-timezone')?.value || 'Asia/Manila';
    return data;
};

App._wizardCollectStep4 = function() {
    const data = {};
    data.dues_billing_mode = document.querySelector('input[name="wiz-billing-mode"]:checked')?.value || 'per_sqm';
    data.pesos_per_sqm = document.getElementById('wiz-per-sqm')?.value || '8.00';
    data.flat_rate_amount = document.getElementById('wiz-flat-rate')?.value || '0.00';
    data.soa_cutoff_day = document.getElementById('wiz-cutoff-day')?.value || '17';
    data.esoa_generation_mode = document.getElementById('wiz-gen-mode')?.value || 'generate_only';
    data.hoa_billing_start_month = document.getElementById('wiz-hoa-start-month')?.value || String(new Date().getMonth() + 1);
    data.hoa_billing_start_year  = document.getElementById('wiz-hoa-start-year')?.value  || String(new Date().getFullYear());
    data.delinquency_unpaid_months_threshold = document.getElementById('wiz-delinq-threshold')?.value || '4';
    return data;
};

App._wizardCollectStep5 = function() {
    const data = {};
    data.penalty_enabled = document.getElementById('wiz-penalty-enabled')?.checked ? '1' : '0';
    data.penalty_type = document.getElementById('wiz-penalty-type')?.value || 'percentage';
    data.penalty_rate = document.getElementById('wiz-penalty-rate')?.value || '2.00';
    data.penalty_grace_days = document.getElementById('wiz-grace-days')?.value || '30';
    data.penalty_cap_pct = document.getElementById('wiz-penalty-cap')?.value || '0';
    data.auto_calculate_late_fees = document.getElementById('wiz-auto-late')?.checked ? '1' : '0';
    data.late_fee_percentage = document.getElementById('wiz-late-pct')?.value || '5';
    data.late_fee_cap_days = document.getElementById('wiz-late-cap')?.value || '90';
    data.penalty_effective_date = document.getElementById('wiz-penalty-effective')?.value || '';
    return data;
};

App._wizardCollectStep6 = function() {
    const data = {};
    const host = document.getElementById('wiz-smtp-host')?.value?.trim() || '';
    const pass = document.getElementById('wiz-smtp-pass')?.value || '';
    if (host) data.smtp_host = host;
    data.smtp_port = document.getElementById('wiz-smtp-port')?.value || '587';
    data.smtp_secure = document.getElementById('wiz-smtp-secure')?.value || 'tls';
    const smtpUser = document.getElementById('wiz-smtp-user')?.value?.trim() || '';
    if (smtpUser) data.smtp_user = smtpUser;
    if (pass && pass !== '') data.smtp_pass = pass;
    data.smtp_from_name = document.getElementById('wiz-smtp-from-name')?.value?.trim() || '';
    data.smtp_reply_to  = document.getElementById('wiz-smtp-reply-to')?.value?.trim() || '';
    data.reminder_language = document.getElementById('wiz-reminder-language')?.value || 'en';
    return data;
};

App._wizardCollectStep7 = function() {
    const data = {};
    data.overdue_reminder_enabled = document.getElementById('wiz-reminder-enabled')?.checked ? '1' : '0';
    data.overdue_reminder_day = document.getElementById('wiz-reminder-day')?.value || '14';
    data.overdue_reminder_frequency = document.getElementById('wiz-reminder-freq')?.value || 'monthly';
    data.enable_collection_tracking = document.getElementById('wiz-collection-tracking')?.checked ? '1' : '0';
    data.dues_due_day_offset = document.getElementById('wiz-due-day-offset')?.value || '15';
    return data;
};

App._wizardCollectStep8 = function() {
    const data = {};
    document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
        data[el.dataset.key] = el.checked ? '1' : '0';
    });
    data.module_properties_enabled = '1';
    return data;
};

// ── Validate Step Data ─────────────────────────────────────────────────────
App._wizardValidateStep = function(step, data) {
    const handler = WIZARD_STEP_HANDLERS[step];
    if (handler && handler.validate && typeof this[handler.validate] === 'function') {
        return this[handler.validate](data);
    }
    return null;
};

App._wizardValidateStep1 = function(data) {
    if (!data.company_name) return 'Please enter your HOA / Subdivision name.';
    if (!data.hoa_contact_email) return 'Please enter a contact email address.';
    if (data.hoa_contact_email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.hoa_contact_email)) {
        return 'Please enter a valid email address.';
    }
    return null;
};

App._wizardValidateStep4 = function(data) {
    if (!data.hoa_billing_start_month || !data.hoa_billing_start_year
        || Number.parseInt(data.hoa_billing_start_year, 10) < 2000
        || Number.parseInt(data.hoa_billing_start_year, 10) > 2100) {
        return 'Please set a valid HOA billing start month and year.';
    }
    if (!data.delinquency_unpaid_months_threshold
        || Number.parseInt(data.delinquency_unpaid_months_threshold, 10) < 1) {
        return 'Delinquency threshold must be at least 1 month.';
    }
    if (data.dues_billing_mode === 'per_sqm'
        && (!data.pesos_per_sqm || Number.parseFloat(data.pesos_per_sqm) <= 0)) {
        return 'Please enter a valid rate per square meter.';
    }
    if (data.dues_billing_mode === 'flat_rate'
        && (!data.flat_rate_amount || Number.parseFloat(data.flat_rate_amount) <= 0)) {
        return 'Please enter a valid flat rate amount.';
    }
    return null;
};

App._wizardValidateStep6 = function(data) {
    const host = data.smtp_host || this.setupWizardState.settings.smtp_host || '';
    const user = data.smtp_user || this.setupWizardState.settings.smtp_user || '';
    if (host && !user) return 'Please enter the SMTP username/email.';
    return null;
};

App._wizardValidateStep10 = function() {
    const st = this.setupWizardState;
    if (!st.acceptTerms) return 'Please tick the Terms of Service checkbox to continue.';
    if (!st.acceptDpa)   return 'Please tick the Data Privacy Act acknowledgement to continue.';
    return null;
};

// ── Event Binding ──────────────────────────────────────────────────────────
App._wizardBindEvents = function(container) {
    // Next button
    container.querySelector('#wizard-next')?.addEventListener('click', () => this._wizardNext(container));

    // Previous button
    container.querySelector('#wizard-prev')?.addEventListener('click', () => this._wizardPrev(container));

    // Skip step
    container.querySelector('#wizard-skip-step')?.addEventListener('click', () => this._wizardSkipStep(container));

    // Skip all (use defaults)
    container.querySelector('#wizard-skip-all')?.addEventListener('click', () => this._wizardSkipAll(container));

    // Launch button (step 7)
    container.querySelector('#wizard-launch')?.addEventListener('click', () => this._wizardLaunch(container));

    // Step indicator click (go to completed steps)
    container.querySelectorAll('.wizard-step-dot[data-step]').forEach(dot => {
        dot.addEventListener('click', () => {
            const target = Number.parseInt(dot.dataset.step);
            if (target < this.setupWizardState.currentStep) {
                this.setupWizardState.currentStep = target;
                this.renderSetupWizardPage(document.querySelector('main') || container);
            }
        });
    });
};

App._wizardBindStepEvents = function(container, step) {
    const handler = WIZARD_STEP_HANDLERS[step];
    if (handler && handler.bind && typeof this[handler.bind] === 'function') {
        this[handler.bind](container);
    }
};

App._wizardBindStep1 = function(/* container */) {
    // Identity step has no special bindings beyond default change tracking.
};

App._wizardBindStep4 = function(container) {
    // Billing mode toggle
    container.querySelectorAll('input[name="wiz-billing-mode"]').forEach(radio => {
        radio.addEventListener('change', () => {
            const isSqm = radio.value === 'per_sqm';
            const sqmGroup = container.querySelector('#wiz-sqm-rate-group');
            const flatGroup = container.querySelector('#wiz-flat-rate-group');
            if (sqmGroup) sqmGroup.style.display = isSqm ? '' : 'none';
            if (flatGroup) flatGroup.style.display = isSqm ? 'none' : '';
            radio.closest('.card')?.classList.add('border-success');
            container.querySelectorAll('input[name="wiz-billing-mode"]').forEach(r => {
                if (r !== radio) r.closest('.card')?.classList.remove('border-success');
            });
        });
    });
};

App._wizardBindStep5 = function(container) {
    container.querySelector('#wiz-penalty-enabled')?.addEventListener('change', function() {
        const details = container.querySelector('#wiz-penalty-details');
        if (details) details.style.display = this.checked ? '' : 'none';
    });
    container.querySelector('#wiz-penalty-type')?.addEventListener('change', function() {
        const suffix = container.querySelector('#wiz-penalty-suffix');
        if (suffix) suffix.innerHTML = this.value === 'percentage' ? '%' : '&#8369;';
    });
};

App._wizardBindStep7 = function(container) {
    container.querySelector('#wiz-reminder-enabled')?.addEventListener('change', function() {
        const details = container.querySelector('#wiz-reminder-details');
        if (details) details.style.display = this.checked ? '' : 'none';
    });
};

App._wizardBindStep6 = function(container) {
    // SMTP preset buttons
    container.querySelectorAll('.wiz-smtp-preset').forEach(btn => {
        btn.addEventListener('click', () => {
            const provider = btn.dataset.provider;
            const preset = SMTP_PRESETS[provider];
            if (!preset) return;
            container.querySelectorAll('.wiz-smtp-preset').forEach(b => b.classList.replace('btn-success', 'btn-outline-secondary'));
            btn.classList.replace('btn-outline-secondary', 'btn-success');
            if (preset.host) {
                container.querySelector('#wiz-smtp-host').value = preset.host;
                container.querySelector('#wiz-smtp-port').value = preset.port;
                container.querySelector('#wiz-smtp-secure').value = preset.secure;
            }
            const note = container.querySelector('#wiz-smtp-provider-note');
            if (note) {
                note.innerHTML = preset.note;
                note.style.display = preset.note ? '' : 'none';
            }
        });
    });

    // Toggle password visibility
    container.querySelector('#wiz-smtp-toggle-pass')?.addEventListener('click', () => {
        const input = container.querySelector('#wiz-smtp-pass');
        const icon = container.querySelector('#wiz-smtp-toggle-pass i');
        if (!input || !icon) return;
        if (input.type === 'password') {
            input.type = 'text';
            icon.className = 'bi bi-eye-slash';
        } else {
            input.type = 'password';
            icon.className = 'bi bi-eye';
        }
    });

    container.querySelector('#wiz-smtp-test-conn')?.addEventListener('click', () => this._wizardTestSmtp(container, false));
    container.querySelector('#wiz-smtp-test-send')?.addEventListener('click', () => this._wizardTestSmtp(container, true));
};

App._wizardBindStep8 = function(container) {
    // Enable/disable all buttons
    container.querySelector('#wiz-enable-all')?.addEventListener('click', () => {
        container.querySelectorAll('.wiz-module-toggle:not(:disabled), .wiz-feature-toggle').forEach(el => {
            el.checked = true;
            const card = el.closest('.card');
            if (card) { card.classList.add('border-success'); card.classList.remove('opacity-50'); }
        });
        container.querySelectorAll('.wiz-module-toggle[disabled]').forEach(el => {
            const reqKey = el.dataset.requires;
            if (reqKey) {
                const parent = container.querySelector(`#wiz-${reqKey}`);
                if (parent?.checked) {
                    el.disabled = false;
                    el.checked = true;
                    const card = el.closest('.card');
                    if (card) { card.classList.add('border-success'); card.classList.remove('opacity-50'); }
                }
            }
        });
    });
    container.querySelector('#wiz-disable-all')?.addEventListener('click', () => {
        container.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
            if (el.closest('.card')?.querySelector('.badge.bg-success-subtle')) return; // skip required
            el.checked = false;
            const card = el.closest('.card');
            if (card) card.classList.remove('border-success');
        });
        container.querySelectorAll('.wiz-module-toggle[data-requires]').forEach(el => {
            const reqKey = el.dataset.requires;
            if (reqKey) {
                const parent = container.querySelector(`#wiz-${reqKey}`);
                if (!parent?.checked) {
                    el.checked = false;
                    el.disabled = true;
                    const card = el.closest('.card');
                    if (card) { card.classList.remove('border-success'); card.classList.add('opacity-50'); }
                }
            }
        });
    });
    container.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
        el.addEventListener('change', function() {
            const card = this.closest('.card');
            if (card) card.classList.toggle('border-success', this.checked);

            const myKey = this.dataset.key;
            if (!this.checked) {
                container.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                    dep.checked = false;
                    dep.disabled = true;
                    const depCard = dep.closest('.card');
                    if (depCard) { depCard.classList.remove('border-success'); depCard.classList.add('opacity-50'); }
                });
            } else {
                container.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                    dep.disabled = false;
                    const depCard = dep.closest('.card');
                    if (depCard) depCard.classList.remove('opacity-50');
                });
            }
        });
    });

    // Chart of Accounts seed button (Step 8 extension)
    container.querySelector('#wiz-seed-coa')?.addEventListener('click', () => this._wizardSeedCoa(container));
};

// ── Navigation Actions ─────────────────────────────────────────────────────
App._wizardNext = async function(container) {
    const st = this.setupWizardState;
    if (st.saving) return;

    // Collect & validate
    const data = this._wizardCollectStepData(st.currentStep);
    const error = this._wizardValidateStep(st.currentStep, data);
    if (error) {
        this.showNotification(error, 'warning');
        return;
    }

    // Save step data
    st.saving = true;
    const nextBtn = container.querySelector('#wizard-next');
    if (nextBtn) { nextBtn.disabled = true; nextBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...'; }

    const res = await this.api('save_setup_wizard', { step: st.currentStep, settings: data }, 'POST');

    st.saving = false;
    if (nextBtn) { nextBtn.disabled = false; nextBtn.innerHTML = 'Save & Continue <i class="bi bi-arrow-right ms-1"></i>'; }

    if (!res || res.status !== 'success') {
        this.showNotification(res?.message || 'Failed to save. Please try again.', 'danger');
        return;
    }

    // Merge saved data into local state
    Object.assign(st.settings, data);

    // Handle logo upload for step 1
    if (st.currentStep === 1) {
        const logoInput = document.getElementById('wiz-logo');
        if (logoInput?.files?.length > 0) {
            await this._wizardUploadLogo(logoInput.files[0]);
        }
    }

    // Advance to next step
    st.currentStep++;
    this.showNotification('Saved!', 'success');

    // Re-render full wizard (updates stepper, title, content, nav)
    const main = document.querySelector('main') || container;
    this.renderSetupWizardPage(main);
};

App._wizardPrev = function(container) {
    const st = this.setupWizardState;
    if (st.currentStep > 1) {
        st.currentStep--;
        const main = document.querySelector('main') || container;
        this.renderSetupWizardPage(main);
    }
};

App._wizardSkipStep = async function(container) {
    const st = this.setupWizardState;
    const stepDef = WIZARD_STEPS[st.currentStep - 1];
    if (stepDef?.mandatory) {
        this.showNotification(`"${stepDef.title}" is required and cannot be skipped. Please complete the highlighted fields.`, 'warning');
        return;
    }
    st.currentStep++;
    const main = document.querySelector('main') || container;
    this.renderSetupWizardPage(main);
};

App._wizardSkipAll = async function(container) {
    if (!confirm('Are you sure you want to skip setup? Default values will be used. You can configure everything later from the Settings page.')) return;

    const res = await this.api('skip_setup_wizard', {}, 'POST');
    if (res?.status === 'success') {
        this.setupWizardState.loaded = false;
        this.settings = null; // Force reload settings
        this.showNotification('Setup skipped. Welcome to your HOA system!', 'info');
        window.location.hash = '/dashboard';
    }
};

App._wizardLaunch = async function(container) {
    const st = this.setupWizardState;
    if (st.saving || st.launching) return;

    // Final consent gate — enforced server-side too.
    if (!st.acceptTerms || !st.acceptDpa) {
        this.showNotification('Please accept both the Terms of Service and the Data Privacy Act notice before launching.', 'warning');
        return;
    }

    st.launching = true;
    const btn = container.querySelector('#wizard-launch');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Launching...'; }

    // Step 1 — record the operating board's acceptance.
    const consent = await this.api('accept_terms_and_dpa', {
        accept_terms: true,
        accept_dpa: true,
    }, 'POST');
    if (!consent || consent.status !== 'success') {
        st.launching = false;
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-rocket-takeoff me-2"></i>Launch My HOA System'; }
        this.showNotification(consent?.message || 'Could not record your consent. Please try again.', 'danger');
        return;
    }

    // Step 2 — mark the wizard complete.
    const res = await this.api('complete_setup_wizard', {}, 'POST');
    st.launching = false;

    if (res?.status === 'success') {
        st.loaded = false;
        this.settings = null; // Force settings reload on next page render.
        this.showNotification(res.message || 'Your HOA system is ready!', 'success');
        window.location.hash = '/dashboard';
    } else {
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-rocket-takeoff me-2"></i>Launch My HOA System'; }
        this.showNotification(res?.message || 'Failed to complete setup.', 'danger');
    }
};

// ── Logo Upload ────────────────────────────────────────────────────────────
App._wizardUploadLogo = async function(file) {
    const formData = new FormData();
    formData.append('action', 'save_settings');
    formData.append('logo', file);
    formData.append('csrf_token', this.user?.csrf_token || '');

    try {
        const resp = await fetch(this.apiBaseUrl, { method: 'POST', body: formData });
        const result = await resp.json();
        if (result.status === 'success') {
            // Reload settings to get new logo URL
            const settingsData = await this.api('get_settings', {}, 'GET');
            if (settingsData) {
                this.settings = settingsData.settings;
                this.setupWizardState.settings.logo = settingsData.settings.logo;
                this.setupWizardState.settings.logo_url = settingsData.settings.logo_url;
            }
        }
    } catch (e) {
        console.warn('Logo upload failed:', e);
    }
};

// ── SMTP Test ──────────────────────────────────────────────────────────────
App._wizardTestSmtp = async function(container, sendEmail) {
    const st = this.setupWizardState;
    if (st.smtpTesting) return;

    const host = container.querySelector('#wiz-smtp-host')?.value?.trim() || '';
    const port = container.querySelector('#wiz-smtp-port')?.value || '587';
    const secure = container.querySelector('#wiz-smtp-secure')?.value || 'tls';
    const user = container.querySelector('#wiz-smtp-user')?.value?.trim() || '';
    const pass = container.querySelector('#wiz-smtp-pass')?.value || '';
    const testEmail = sendEmail ? (container.querySelector('#wiz-smtp-test-email')?.value?.trim() || '') : '';

    if (!host || !user || !pass) {
        this.showNotification('Please fill in SMTP host, username, and password first.', 'warning');
        return;
    }
    if (sendEmail && !testEmail) {
        this.showNotification('Please enter an email address to send the test to.', 'warning');
        return;
    }

    st.smtpTesting = true;
    const resultDiv = container.querySelector('#wiz-smtp-test-result');
    if (resultDiv) resultDiv.innerHTML = '<span class="text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Testing...</span>';

    const payload = { smtp_host: host, smtp_port: port, smtp_secure: secure, smtp_user: user, smtp_pass: pass };
    if (testEmail) payload.test_email = testEmail;

    const res = await this.api('test_wizard_smtp', payload, 'POST');

    st.smtpTesting = false;
    if (resultDiv) {
        if (res?.status === 'success') {
            resultDiv.innerHTML = `<span class="text-success"><i class="bi bi-check-circle me-1"></i>${this.sanitizeHTML(res.message)}</span>`;
            st.smtpVerified = true;
        } else {
            resultDiv.innerHTML = `<span class="text-danger"><i class="bi bi-x-circle me-1"></i>${this.sanitizeHTML(res?.message || 'Test failed.')}</span>`;
        }
    }
};

// ═══════════════════════════════════════════════════════════════════════════
// NEW STEPS — Officers (#2), Team (#3), Properties Import (#9), Step 10 bind
// ═══════════════════════════════════════════════════════════════════════════

// ── Position labels (must match backend HOA_OFFICER_POSITIONS) ─────────────
const HOA_OFFICER_POSITIONS = [
    { value: 'president',      label: 'President' },
    { value: 'vice_president', label: 'Vice President' },
    { value: 'treasurer',      label: 'Treasurer' },
    { value: 'secretary',      label: 'Secretary' },
    { value: 'auditor',        label: 'Auditor' },
    { value: 'board_member',   label: 'Board Member' },
    { value: 'other',          label: 'Other (specify)' },
];

const HOA_INVITE_ROLES = [
    { value: 'admin',     label: 'Administrator',   desc: 'Full operational access (recommended for HOA Manager).' },
    { value: 'treasurer', label: 'Treasurer',       desc: 'Billing, payments, financial reports.' },
    { value: 'auditor',   label: 'Auditor',         desc: 'Read-only access to all financial records.' },
    { value: 'staff',     label: 'Office Staff',    desc: 'Limited operational access (no financial editing).' },
];

// ── Step 2: HOA Officers / Board ───────────────────────────────────────────
App._wizardStepOfficers = function() {
    const st = this.setupWizardState;
    const officers = Array.isArray(st.officers) ? st.officers : [];

    const editingNew = st.officersDirtyId === 'new';
    const draftRow = editingNew ? this._wizardOfficerEditorRow({}, 'new') : '';

    const rowsHtml = officers.length === 0 && !editingNew
        ? `<tr><td colspan="5">
                <div class="text-center text-muted py-4">
                    <i class="bi bi-people" style="font-size:2rem"></i>
                    <p class="mb-0 mt-2 small">No officers added yet. Use the button above to add your first one.</p>
                </div>
           </td></tr>`
        : officers.map(o => {
            if (st.officersDirtyId === o.id) return this._wizardOfficerEditorRow(o, o.id);
            const positionLabel = HOA_OFFICER_POSITIONS.find(p => p.value === o.position)?.label
                || this.sanitizeHTML(o.position_label || o.position);
            return `
                <tr data-officer-id="${o.id}">
                    <td class="fw-medium">${this.sanitizeHTML(o.full_name)}</td>
                    <td><span class="badge bg-success-subtle text-success">${this.sanitizeHTML(positionLabel)}</span></td>
                    <td class="small text-muted">${this.sanitizeHTML(o.term_start || '')}${o.term_end ? ' &rarr; ' + this.sanitizeHTML(o.term_end) : ''}</td>
                    <td class="small">${o.is_active === '1' || o.is_active === 1 ? '<span class="text-success"><i class="bi bi-check-circle"></i> Active</span>' : '<span class="text-muted"><i class="bi bi-circle"></i> Inactive</span>'}</td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-outline-secondary wiz-officer-edit" data-id="${o.id}" type="button" aria-label="Edit ${this.sanitizeHTML(o.full_name)}"><i class="bi bi-pencil"></i></button>
                        <button class="btn btn-sm btn-outline-danger wiz-officer-delete" data-id="${o.id}" type="button" aria-label="Delete ${this.sanitizeHTML(o.full_name)}"><i class="bi bi-trash"></i></button>
                    </td>
                </tr>`;
        }).join('');

    return `
    <div class="alert alert-info small d-flex gap-2" role="alert">
        <i class="bi bi-info-circle-fill flex-shrink-0 mt-1"></i>
        <div>
            <strong>What is this for?</strong> Your board officers' names appear on official receipts,
            DHSUD reports, statements of account, and the public board page. Add at least the
            <strong>President</strong> and <strong>Treasurer</strong>. You can update this list anytime
            in <em>Settings &rarr; HOA Officers</em>.
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h6 class="fw-semibold mb-0"><i class="bi bi-people me-2 text-success"></i>Current Board Roster</h6>
        <button class="btn btn-sm btn-success" id="wiz-officer-add" type="button" ${editingNew ? 'disabled' : ''}>
            <i class="bi bi-plus-circle me-1"></i>Add Officer
        </button>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Position</th>
                    <th scope="col">Term</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody id="wiz-officers-tbody">
                ${draftRow}
                ${rowsHtml}
            </tbody>
        </table>
    </div>

    ${st.officersLoading ? '<div class="text-center text-muted py-3"><span class="spinner-border spinner-border-sm me-2"></span>Loading officers&hellip;</div>' : ''}

    <p class="small text-muted mt-3 mb-0">
        <i class="bi bi-shield-lock me-1"></i>Officer phone numbers and email addresses are stored
        privately and are never shown on the public homeowner portal.
    </p>`;
};

// ── Officer edit row (inline form) ─────────────────────────────────────────
App._wizardOfficerEditorRow = function(officer, id) {
    const o = officer || {};
    const idStr = String(id);
    return `
    <tr class="table-light wiz-officer-editor" data-officer-id="${idStr}">
        <td colspan="5">
            <div class="row g-2">
                <div class="col-md-4">
                    <label class="form-label small mb-1" for="wiz-of-name-${idStr}">Full Name <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="text" class="form-control form-control-sm" id="wiz-of-name-${idStr}" value="${this.sanitizeHTML(o.full_name || '')}" maxlength="150" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label small mb-1" for="wiz-of-pos-${idStr}">Position <span class="text-danger" aria-hidden="true">*</span></label>
                    <select class="form-select form-select-sm" id="wiz-of-pos-${idStr}" required>
                        ${HOA_OFFICER_POSITIONS.map(p => `<option value="${p.value}" ${o.position === p.value ? 'selected' : ''}>${p.label}</option>`).join('')}
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-1" for="wiz-of-start-${idStr}">Term Start</label>
                    <input type="date" class="form-control form-control-sm" id="wiz-of-start-${idStr}" value="${this.sanitizeHTML(o.term_start || '')}">
                </div>
                <div class="col-md-2">
                    <label class="form-label small mb-1" for="wiz-of-end-${idStr}">Term End</label>
                    <input type="date" class="form-control form-control-sm" id="wiz-of-end-${idStr}" value="${this.sanitizeHTML(o.term_end || '')}">
                </div>
                <div class="col-md-1 d-flex align-items-end pb-1">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="wiz-of-active-${idStr}" ${o.is_active === undefined || o.is_active === '1' || o.is_active === 1 ? 'checked' : ''}>
                        <label class="form-check-label small" for="wiz-of-active-${idStr}">Active</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label small mb-1" for="wiz-of-pos-label-${idStr}">Position Label <span class="text-muted">(if "Other")</span></label>
                    <input type="text" class="form-control form-control-sm" id="wiz-of-pos-label-${idStr}" value="${this.sanitizeHTML(o.position_label || '')}" maxlength="100" placeholder="e.g. PRO, Asst. Treasurer">
                </div>
                <div class="col-md-4">
                    <label class="form-label small mb-1" for="wiz-of-email-${idStr}">Email <span class="text-muted">(private)</span></label>
                    <input type="email" class="form-control form-control-sm" id="wiz-of-email-${idStr}" value="${this.sanitizeHTML(o.email || '')}" maxlength="255" autocomplete="off">
                </div>
                <div class="col-md-4">
                    <label class="form-label small mb-1" for="wiz-of-phone-${idStr}">Phone <span class="text-muted">(private)</span></label>
                    <input type="tel" class="form-control form-control-sm" id="wiz-of-phone-${idStr}" value="${this.sanitizeHTML(o.phone || '')}" maxlength="50" autocomplete="off">
                </div>
                <div class="col-12 d-flex justify-content-end gap-2 mt-2">
                    <button class="btn btn-sm btn-outline-secondary wiz-officer-cancel" data-id="${idStr}" type="button">Cancel</button>
                    <button class="btn btn-sm btn-success wiz-officer-save" data-id="${idStr}" type="button">
                        <i class="bi bi-check-lg me-1"></i>Save Officer
                    </button>
                </div>
            </div>
        </td>
    </tr>`;
};

// ── Officer step bindings + load ───────────────────────────────────────────
App._wizardBindStepOfficers = function(container) {
    const st = this.setupWizardState;

    // Initial fetch (only the first time we visit this step in a session)
    if (!st.officersLoading && (!st.officers || st.officers.length === 0)) {
        this._wizardLoadOfficers(container);
    }

    container.querySelector('#wiz-officer-add')?.addEventListener('click', () => {
        st.officersDirtyId = 'new';
        this._wizardRenderStep(container);
    });

    container.querySelectorAll('.wiz-officer-edit').forEach(btn => {
        btn.addEventListener('click', () => {
            st.officersDirtyId = Number.parseInt(btn.dataset.id, 10);
            // L-2: re-fetch with PII so the editor pre-fills email/phone.
            this._wizardLoadOfficers(container, true);
        });
    });

    container.querySelectorAll('.wiz-officer-cancel').forEach(btn => {
        btn.addEventListener('click', () => {
            st.officersDirtyId = null;
            this._wizardRenderStep(container);
        });
    });

    container.querySelectorAll('.wiz-officer-save').forEach(btn => {
        btn.addEventListener('click', () => this._wizardSaveOfficer(container, btn.dataset.id));
    });

    container.querySelectorAll('.wiz-officer-delete').forEach(btn => {
        btn.addEventListener('click', () => this._wizardDeleteOfficer(container, btn.dataset.id));
    });
};

App._wizardLoadOfficers = async function(container, withPii = false) {
    const st = this.setupWizardState;
    st.officersLoading = true;
    // L-2 fix (2026-04): principle of least exposure — only ship PII
    // (email/phone/notes) to the browser when an editor row is actually open.
    // The read-only roster table never displays those fields.
    const includePii = withPii || st.officersDirtyId !== null ? 1 : 0;
    const res = await this.api('get_hoa_officers', { include_pii: includePii }, 'GET').catch(() => null);
    st.officersLoading = false;
    if (res?.status === 'success') {
        st.officers = Array.isArray(res.data) ? res.data : [];
    } else {
        st.officers = [];
        this.showNotification(res?.message || 'Could not load officers.', 'danger');
    }
    this._wizardRenderStep(container);
};

App._wizardSaveOfficer = async function(container, idStr) {
    const st = this.setupWizardState;
    const idSafe = idStr.replaceAll(/[^a-zA-Z0-9]/g, '');
    const fullName = container.querySelector(`#wiz-of-name-${idSafe}`)?.value?.trim() || '';
    const position = container.querySelector(`#wiz-of-pos-${idSafe}`)?.value || '';
    if (!fullName) { this.showNotification('Officer full name is required.', 'warning'); return; }
    if (!position) { this.showNotification('Please choose a position.', 'warning'); return; }

    const payload = {
        full_name:      fullName,
        position:       position,
        position_label: container.querySelector(`#wiz-of-pos-label-${idSafe}`)?.value?.trim() || '',
        email:          container.querySelector(`#wiz-of-email-${idSafe}`)?.value?.trim() || '',
        phone:          container.querySelector(`#wiz-of-phone-${idSafe}`)?.value?.trim() || '',
        term_start:     container.querySelector(`#wiz-of-start-${idSafe}`)?.value || '',
        term_end:       container.querySelector(`#wiz-of-end-${idSafe}`)?.value || '',
        is_active:      container.querySelector(`#wiz-of-active-${idSafe}`)?.checked ? 1 : 0,
    };
    if (idStr !== 'new') payload.id = Number.parseInt(idStr, 10);

    const saveBtn = container.querySelector(`.wiz-officer-save[data-id="${idStr}"]`);
    if (saveBtn) { saveBtn.disabled = true; saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…'; }

    const res = await this.api('save_hoa_officer', payload, 'POST');
    if (res?.status === 'success') {
        st.officersDirtyId = null;
        this.showNotification(res.message || 'Officer saved.', 'success');
        await this._wizardLoadOfficers(container);
    } else {
        if (saveBtn) { saveBtn.disabled = false; saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Officer'; }
        this.showNotification(res?.message || 'Failed to save officer.', 'danger');
    }
};

App._wizardDeleteOfficer = async function(container, idStr) {
    const st = this.setupWizardState;
    const id = Number.parseInt(idStr, 10);
    const officer = st.officers.find(o => Number.parseInt(o.id, 10) === id);
    if (!officer) return;
    if (!window.confirm(`Remove ${officer.full_name} from the officer roster? This cannot be undone.`)) return;

    const res = await this.api('delete_hoa_officer', { id }, 'POST');
    if (res?.status === 'success') {
        this.showNotification('Officer removed.', 'success');
        await this._wizardLoadOfficers(container);
    } else {
        this.showNotification(res?.message || 'Failed to delete officer.', 'danger');
    }
};

// ── Step 3: Team & Permissions ─────────────────────────────────────────────
App._wizardStepTeam = function() {
    const st = this.setupWizardState;
    return `
    <div class="alert alert-info small d-flex gap-2" role="alert">
        <i class="bi bi-info-circle-fill flex-shrink-0 mt-1"></i>
        <div>
            <strong>Why invite teammates now?</strong> The system works best when each role has its own
            login — so the Treasurer cannot accidentally edit board minutes, and the Secretary cannot
            see homeowner card numbers. Each invited person receives an email with their temporary
            password and is required to change it on first sign-in.
        </div>
    </div>

    <div class="row g-3 mb-4" aria-live="polite">
        <div class="col-md-6">
            <div class="card border-0 bg-light h-100">
                <div class="card-body">
                    <div class="text-muted small">Active admin / staff accounts</div>
                    <div class="display-6 fw-bold text-success" id="wiz-team-admins">${st.teamCounts.admins}</div>
                    <div class="small text-muted">${st.teamCounts.total} total user accounts in this HOA.</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 d-flex align-items-center">
            <p class="small text-muted mb-0">
                You can come back to <em>Administration &rarr; Users</em> at any time to invite, lock,
                or remove accounts. Skipping this step is safe — but you'll need at least one
                administrator besides yourself before launching real billing.
            </p>
        </div>
    </div>

    <div class="card">
        <div class="card-header bg-success bg-opacity-10 fw-semibold">
            <i class="bi bi-person-plus me-2"></i>Invite a Teammate
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small fw-semibold" for="wiz-invite-first">First Name <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="text" class="form-control" id="wiz-invite-first" maxlength="50" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold" for="wiz-invite-last">Last Name <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="text" class="form-control" id="wiz-invite-last" maxlength="50" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold" for="wiz-invite-email">Email Address <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="email" class="form-control" id="wiz-invite-email" maxlength="255" autocomplete="off" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label small fw-semibold" for="wiz-invite-phone">Phone</label>
                    <input type="tel" class="form-control" id="wiz-invite-phone" maxlength="50" autocomplete="off">
                </div>
                <div class="col-12">
                    <label class="form-label small fw-semibold" for="wiz-invite-role">Role <span class="text-danger" aria-hidden="true">*</span></label>
                    <select class="form-select" id="wiz-invite-role">
                        ${HOA_INVITE_ROLES.map(r => `<option value="${r.value}">${r.label} — ${r.desc}</option>`).join('')}
                    </select>
                </div>
            </div>
            <div class="text-end mt-3">
                <button class="btn btn-success" id="wiz-invite-submit" type="button" ${st.teamInviting ? 'disabled' : ''}>
                    <i class="bi bi-send me-1"></i>Send Invite
                </button>
            </div>
            <div id="wiz-invite-result" class="small mt-2" aria-live="polite"></div>
        </div>
    </div>`;
};

App._wizardBindStepTeam = function(container) {
    container.querySelector('#wiz-invite-submit')?.addEventListener('click', () => this._wizardInviteUser(container));
};

App._wizardInviteUser = async function(container) {
    const st = this.setupWizardState;
    if (st.teamInviting) return;

    const first = container.querySelector('#wiz-invite-first')?.value?.trim() || '';
    const last  = container.querySelector('#wiz-invite-last')?.value?.trim()  || '';
    const email = container.querySelector('#wiz-invite-email')?.value?.trim() || '';
    const phone = container.querySelector('#wiz-invite-phone')?.value?.trim() || '';
    const role  = container.querySelector('#wiz-invite-role')?.value || 'admin';

    if (!first || !last) { this.showNotification('First and last name are required.', 'warning'); return; }
    if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { this.showNotification('Please enter a valid email address.', 'warning'); return; }

    st.teamInviting = true;
    const btn = container.querySelector('#wiz-invite-submit');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Sending&hellip;'; }
    const result = container.querySelector('#wiz-invite-result');
    if (result) result.innerHTML = '';

    const res = await this.api('invite_admin_user', {
        first_name: first, last_name: last, email, phone, role,
    }, 'POST');

    st.teamInviting = false;
    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-send me-1"></i>Send Invite'; }

    if (res?.status === 'success') {
        // Clear form, refresh counter (optimistic +1).
        ['wiz-invite-first', 'wiz-invite-last', 'wiz-invite-email', 'wiz-invite-phone'].forEach(id => {
            const el = container.querySelector(`#${id}`);
            if (el) el.value = '';
        });
        st.teamCounts.admins += 1;
        st.teamCounts.total  += 1;
        const counter = container.querySelector('#wiz-team-admins');
        if (counter) counter.textContent = String(st.teamCounts.admins);
        if (result) {
            result.innerHTML = `<span class="text-success"><i class="bi bi-check-circle me-1"></i>${this.sanitizeHTML(res.message || 'Invitation sent.')} Username: <code>${this.sanitizeHTML(res.username || '')}</code></span>`;
        }
    } else {
        if (result) {
            result.innerHTML = `<span class="text-danger"><i class="bi bi-x-circle me-1"></i>${this.sanitizeHTML(res?.message || 'Invitation failed.')}</span>`;
        }
    }
};

// ── Step 9: Properties Import ──────────────────────────────────────────────
App._wizardStepProperties = function() {
    const st = this.setupWizardState;
    const stagedCount = st.propertyRows.length;
    const errCount = st.propertyImportErrors.length;

    return `
    <div class="alert alert-info small d-flex gap-2" role="alert">
        <i class="bi bi-info-circle-fill flex-shrink-0 mt-1"></i>
        <div>
            <strong>Bulk-import your lots so billing can begin.</strong> Upload a CSV file with one
            row per property. The minimum required columns are <code>block</code>, <code>lot</code>,
            <code>lot_area</code>, and <code>model</code>. Owner records can be added later from the
            <em>Homeowners</em> page. Skipping is safe — you can also add properties one-by-one later.
        </div>
    </div>

    <div class="row g-3 align-items-start">
        <div class="col-md-7">
            <div class="card">
                <div class="card-body">
                    <h6 class="fw-semibold mb-2"><i class="bi bi-upload me-2 text-success"></i>Upload CSV</h6>
                    <input type="file" class="form-control" id="wiz-prop-file" accept=".csv,text/csv">
                    <div class="form-text">
                        Maximum 2,000 rows per file. Larger uploads should be split.
                        <a href="#" id="wiz-prop-template">Download CSV template</a>
                    </div>

                    <div class="mt-3" id="wiz-prop-status" aria-live="polite">
                        ${stagedCount > 0
                            ? `<div class="alert alert-success small mb-2 py-2"><i class="bi bi-check-circle me-1"></i><strong>${stagedCount}</strong> rows ready to import.</div>`
                            : ''}
                        ${errCount > 0
                            ? `<div class="alert alert-warning small mb-2 py-2"><i class="bi bi-exclamation-triangle me-1"></i>${errCount} rows had problems and will be skipped. <a href="#" id="wiz-prop-show-errors">Show details</a></div>`
                            : ''}
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button class="btn btn-outline-secondary" id="wiz-prop-clear" type="button" ${stagedCount === 0 ? 'disabled' : ''}>Clear</button>
                        <button class="btn btn-success" id="wiz-prop-import" type="button" ${stagedCount === 0 || st.propertiesImporting ? 'disabled' : ''}>
                            ${st.propertiesImporting
                                ? '<span class="spinner-border spinner-border-sm me-1"></span>Importing&hellip;'
                                : `<i class="bi bi-database-add me-1"></i>Import ${stagedCount} Properties`}
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="card border-0 bg-light h-100">
                <div class="card-body">
                    <div class="text-muted small">Properties currently in the system</div>
                    <div class="display-6 fw-bold text-success">${st.propertiesCount}</div>
                    <hr class="my-2">
                    <h6 class="fw-semibold small">CSV column reference</h6>
                    <ul class="small mb-0 ps-3">
                        <li><code>block</code>, <code>lot</code> — integers, both required.</li>
                        <li><code>lot_area</code> — square meters (decimal allowed).</li>
                        <li><code>model</code> — house model or unit type.</li>
                        <li><code>buyers_acceptance_date</code> — optional, YYYY-MM-DD.</li>
                        <li><code>move_in_date</code> — optional, YYYY-MM-DD.</li>
                        <li><code>status</code> — one of: <em>occupied, unoccupied, for_sale, foreclosed, turnover_pending</em>.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>`;
};

App._wizardBindStepProperties = function(container) {
    container.querySelector('#wiz-prop-file')?.addEventListener('change', (ev) => this._wizardParsePropertyCsv(container, ev.target.files?.[0]));
    container.querySelector('#wiz-prop-clear')?.addEventListener('click', () => {
        const st = this.setupWizardState;
        st.propertyRows = [];
        st.propertyImportErrors = [];
        const fileInput = container.querySelector('#wiz-prop-file');
        if (fileInput) fileInput.value = '';
        this._wizardRenderStep(container);
    });
    container.querySelector('#wiz-prop-import')?.addEventListener('click', () => this._wizardImportProperties(container));
    container.querySelector('#wiz-prop-template')?.addEventListener('click', (ev) => {
        ev.preventDefault();
        const csv = 'block,lot,lot_area,model,buyers_acceptance_date,move_in_date,status\n'
                  + '1,1,120.50,Standard,2024-01-15,2024-02-01,occupied\n'
                  + '1,2,150.00,Deluxe,,,unoccupied\n';
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = 'properties_template.csv';
        document.body.append(a); a.click(); a.remove();
        URL.revokeObjectURL(url);
    });
    container.querySelector('#wiz-prop-show-errors')?.addEventListener('click', (ev) => {
        ev.preventDefault();
        const st = this.setupWizardState;
        const status = container.querySelector('#wiz-prop-status');
        if (!status) return;
        const items = st.propertyImportErrors.slice(0, 50).map(e => `<li>${this.sanitizeHTML(e)}</li>`).join('');
        const more = st.propertyImportErrors.length > 50 ? `<li class="text-muted">…and ${st.propertyImportErrors.length - 50} more.</li>` : '';
        status.insertAdjacentHTML('beforeend', `<div class="border rounded p-2 small bg-white"><strong>Issues found:</strong><ul class="mb-0 ps-3">${items}${more}</ul></div>`);
        ev.target.style.display = 'none';
    });
};

App._wizardParsePropertyCsv = function(container, file) {
    if (!file) return;
    if (file.size > 5 * 1024 * 1024) {
        this.showNotification('CSV file is larger than 5 MB. Please split it into smaller files.', 'warning');
        return;
    }
    const reader = new FileReader();
    reader.onload = () => {
        const text = String(reader.result || '');
        const parsed = this._wizardCsvParse(text);
        if (!parsed.rows.length) {
            this.showNotification('No data rows found in the CSV. Check that the file has a header row.', 'warning');
            return;
        }
        this.setupWizardState.propertyRows = parsed.rows;
        this.setupWizardState.propertyImportErrors = parsed.errors;
        this._wizardRenderStep(container);
    };
    reader.onerror = () => this.showNotification('Could not read the CSV file.', 'danger');
    reader.readAsText(file);
};

// Tiny CSV parser — handles quoted fields, comma inside quotes, CRLF/LF.
App._wizardCsvParse = function(text) {
    const rows = [];
    const errors = [];
    const lines = text.replaceAll('\r\n', '\n').split('\n').filter(l => l.trim() !== '');
    if (lines.length < 2) return { rows, errors };

    const splitLine = (line) => {
        const out = [];
        let cur = '';
        let inQuotes = false;
        for (let i = 0; i < line.length; i++) {
            const ch = line[i];
            if (ch === '"') {
                if (inQuotes && line[i + 1] === '"') { cur += '"'; i++; }
                else { inQuotes = !inQuotes; }
            } else if (ch === ',' && !inQuotes) {
                out.push(cur); cur = '';
            } else {
                cur += ch;
            }
        }
        out.push(cur);
        return out.map(s => s.trim());
    };

    const headers = splitLine(lines[0]).map(h => h.toLowerCase());
    const required = ['block', 'lot', 'lot_area', 'model'];
    for (const r of required) {
        if (!headers.includes(r)) {
            errors.push(`Required column "${r}" is missing from the header row.`);
        }
    }
    if (errors.length) return { rows, errors };

    for (let i = 1; i < lines.length; i++) {
        const cols = splitLine(lines[i]);
        if (cols.length === 1 && cols[0] === '') continue;
        const row = {};
        headers.forEach((h, idx) => { row[h] = cols[idx] !== undefined ? cols[idx] : ''; });
        rows.push(row);
    }
    if (rows.length > 2000) {
        errors.push(`File has ${rows.length} rows; only the first 2,000 will be imported.`);
        rows.length = 2000;
    }
    return { rows, errors };
};

App._wizardImportProperties = async function(container) {
    const st = this.setupWizardState;
    if (st.propertiesImporting || st.propertyRows.length === 0) return;

    st.propertiesImporting = true;
    this._wizardRenderStep(container);

    const res = await this.api('import_properties_csv', { rows: st.propertyRows }, 'POST');
    st.propertiesImporting = false;

    if (res?.status === 'success') {
        const inserted = Number.parseInt(res.inserted || 0, 10);
        const skipped  = Number.parseInt(res.skipped  || 0, 10);
        const apiErrors = Array.isArray(res.errors) ? res.errors : [];
        st.propertiesCount += inserted;
        st.propertyRows = [];
        st.propertyImportErrors = apiErrors;
        this.showNotification(`Imported ${inserted} properties${skipped ? ` (${skipped} duplicates skipped)` : ''}${apiErrors.length ? `, ${apiErrors.length} rows had problems.` : '.'}`, apiErrors.length ? 'warning' : 'success');
    } else {
        this.showNotification(res?.message || 'Import failed.', 'danger');
    }
    this._wizardRenderStep(container);
};

// ── Step 8 helper: Seed Chart of Accounts ──────────────────────────────────
App._wizardSeedCoa = async function(container) {
    const st = this.setupWizardState;
    if (st.coaSeeding) return;
    const btn = container.querySelector('#wiz-seed-coa');
    const result = container.querySelector('#wiz-coa-result');

    st.coaSeeding = true;
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Seeding&hellip;'; }
    if (result) result.innerHTML = '';

    const res = await this.api('seed_chart_of_accounts', {}, 'POST');
    st.coaSeeding = false;
    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-plus-circle me-1"></i>Seed Accounts'; }

    if (res?.status === 'success') {
        const inserted = Number.parseInt(res.inserted || 0, 10);
        st.coaCount += inserted;
        const counter = container.querySelector('#wiz-coa-count-display');
        if (counter) counter.textContent = String(st.coaCount);
        if (result) {
            result.innerHTML = inserted > 0
                ? `<div class="alert alert-success small py-2 mb-0"><i class="bi bi-check-circle me-1"></i>${this.sanitizeHTML(res.message || `Added ${inserted} accounts.`)}</div>`
                : `<div class="alert alert-light small py-2 mb-0 border"><i class="bi bi-info-circle me-1"></i>${this.sanitizeHTML(res.message || 'Your chart of accounts is already seeded.')}</div>`;
        }
    } else {
        if (result) result.innerHTML = `<div class="alert alert-danger small py-2 mb-0">${this.sanitizeHTML(res?.message || 'Failed to seed accounts.')}</div>`;
    }
};

// ── Step 10 (Review) bind: consent checkboxes ─────────────────────────────
App._wizardBindStep10 = function(container) {
    const st = this.setupWizardState;
    const terms = container.querySelector('#wiz-accept-terms');
    const dpa   = container.querySelector('#wiz-accept-dpa');
    if (terms) terms.addEventListener('change', () => { st.acceptTerms = terms.checked; });
    if (dpa)   dpa.addEventListener('change',   () => { st.acceptDpa   = dpa.checked; });
};
