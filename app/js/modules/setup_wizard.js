/**
 * Setup Wizard Module — First-login configuration for new HOA tenants.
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

// ── State ──────────────────────────────────────────────────────────────────
App.setupWizardState = {
    currentStep: 1,
    totalSteps: 7,
    settings: {},
    dirty: {},       // Unsaved changes per step
    saving: false,
    smtpTesting: false,
    smtpVerified: false,
    loaded: false
};

// ── Step Definitions ───────────────────────────────────────────────────────
const WIZARD_STEPS = [
    { num: 1, key: 'identity',   icon: 'bi-building',       title: 'HOA Identity',       desc: 'Tell us about your HOA' },
    { num: 2, key: 'billing',    icon: 'bi-receipt',         title: 'Monthly Dues',       desc: 'How you charge homeowners' },
    { num: 3, key: 'penalties',  icon: 'bi-exclamation-triangle', title: 'Penalties & Fees', desc: 'Late payment policies' },
    { num: 4, key: 'reminders',  icon: 'bi-bell',           title: 'Payment Reminders',  desc: 'Automated notices' },
    { num: 5, key: 'email',      icon: 'bi-envelope-at',    title: 'Email Setup',        desc: 'Configure your outgoing email' },
    { num: 6, key: 'modules',    icon: 'bi-grid-3x3-gap',   title: 'Features',           desc: 'Choose what to enable' },
    { num: 7, key: 'review',     icon: 'bi-rocket-takeoff', title: 'Review & Launch',    desc: 'Confirm and go live' },
];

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
            <div class="text-center text-muted"><div class="spinner-border text-success mb-3"></div><p>Loading setup wizard...</p></div></div>`;
        const res = await this.api('get_setup_wizard', {}, 'GET');
        if (!res || res.status !== 'success') {
            container.innerHTML = '<div class="alert alert-danger m-4">Failed to load wizard data.</div>';
            return;
        }
        st.settings = res.data.settings || {};
        // Always start at step 1 — let user navigate forward. Backend step is a suggestion only.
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
                    ? `${st.currentStep > 2 ? '<button class="btn btn-link text-muted btn-sm" id="wizard-skip-step">Skip this step</button>' : ''}
                       <button class="btn btn-success" id="wizard-next">Save & Continue <i class="bi bi-arrow-right ms-1"></i></button>`
                    : '<button class="btn btn-success btn-lg px-4" id="wizard-launch"><i class="bi bi-rocket-takeoff me-2"></i>Launch My HOA System</button>'}
            </div>
        </div>
    </div>`;
};

// ── Render Individual Steps ────────────────────────────────────────────────
App._wizardRenderStep = function(container) {
    const st = this.setupWizardState;
    const content = container.querySelector('#wizard-step-content');
    if (!content) return;

    switch (st.currentStep) {
        case 1: content.innerHTML = this._wizardStep1(); break;
        case 2: content.innerHTML = this._wizardStep2(); break;
        case 3: content.innerHTML = this._wizardStep3(); break;
        case 4: content.innerHTML = this._wizardStep4(); break;
        case 5: content.innerHTML = this._wizardStep5(); break;
        case 6: content.innerHTML = this._wizardStep6(); break;
        case 7: content.innerHTML = this._wizardStep7(); break;
    }

    // Bind step-specific events after rendering
    this._wizardBindStepEvents(container, st.currentStep);
};

// ── Step 1: HOA Identity ───────────────────────────────────────────────────
App._wizardStep1 = function() {
    const s = this.setupWizardState.settings;
    const name = this.sanitizeHTML(s.company_name || '');
    const addr = this.sanitizeHTML(s.hoa_address || '');
    const email = this.sanitizeHTML(s.hoa_contact_email || '');
    const phone = this.sanitizeHTML(s.hoa_contact_phone || '');
    const tin = this.sanitizeHTML(s.tin_id || '');
    const dhsud = this.sanitizeHTML(s.dhsud_registration_number || '');

    return `
    <div class="alert alert-info alert-dismissible fade show small" role="alert">
        <i class="bi bi-lightbulb me-1"></i> Start with the basics — your HOA's name, address, and contact information. This appears on invoices, emails, and reports.
        <button type="button" class="btn-close btn-close-sm" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <div class="row g-3">
        <div class="col-12">
            <label class="form-label fw-semibold" for="wiz-company-name">HOA / Subdivision Name <span class="text-danger">*</span></label>
            <input type="text" class="form-control form-control-lg" id="wiz-company-name" value="${name}"
                placeholder="e.g. Greenfield Heights HOA" maxlength="200" required>
            <div class="form-text">The official name of your homeowners association.</div>
        </div>
        <div class="col-12">
            <label class="form-label fw-semibold" for="wiz-hoa-address">Complete Address</label>
            <textarea class="form-control" id="wiz-hoa-address" rows="2" maxlength="500"
                placeholder="e.g. Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas">${addr}</textarea>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-contact-email">Contact Email <span class="text-danger">*</span></label>
            <input type="email" class="form-control" id="wiz-contact-email" value="${email}"
                placeholder="admin@yourhoa.com">
            <div class="form-text">Used as the reply-to address for system emails.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-contact-phone">Contact Phone</label>
            <input type="tel" class="form-control" id="wiz-contact-phone" value="${phone}"
                placeholder="(043) 555-1234" maxlength="50">
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-tin">TIN (Tax ID)</label>
            <input type="text" class="form-control" id="wiz-tin" value="${tin}"
                placeholder="000-000-000-000" maxlength="50">
            <div class="form-text">Appears on official receipts and financial documents.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-dhsud">DHSUD Registration Number</label>
            <input type="text" class="form-control" id="wiz-dhsud" value="${dhsud}"
                placeholder="e.g. DHSUD-IV-0001-2024" maxlength="100">
            <div class="form-text">Your HOA's DHSUD registration per RA 9904. Optional but recommended.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label fw-semibold" for="wiz-logo">HOA Logo</label>
            <input type="file" class="form-control" id="wiz-logo" accept="image/jpeg,image/png,image/gif,image/webp">
            <div class="form-text">JPG, PNG, GIF or WEBP. Used on invoices & emails.</div>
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
            <div class="col-md-6">
                <label class="form-label fw-semibold" for="wiz-reminder-day">Send Reminder On</label>
                <select class="form-select" id="wiz-reminder-day">
                    ${Array.from({length: 28}, (_, i) => i + 1).map(d =>
                        `<option value="${d}" ${Number.parseInt(day, 10) === d ? 'selected' : ''}>${d}${d === 1 ? 'st' : d === 2 ? 'nd' : d === 3 ? 'rd' : 'th'} of each month</option>`
                    ).join('')}
                </select>
                <div class="form-text">Reminders are sent on this day every month.</div>
            </div>
            <div class="col-md-6">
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
            <label class="form-label fw-semibold" for="wiz-smtp-pass">Password / App Password <span class="text-danger">*</span></label>
            <div class="input-group">
                <input type="password" class="form-control" id="wiz-smtp-pass" value="" placeholder="${hasPass ? '(saved — enter new to change)' : 'Enter your email password'}">
                <button class="btn btn-outline-secondary" type="button" id="wiz-smtp-toggle-pass" title="Show/hide password">
                    <i class="bi bi-eye"></i>
                </button>
            </div>
            <div class="form-text">For Gmail: use an <strong>App Password</strong>, not your regular password.</div>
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
        <button class="btn btn-sm btn-outline-success me-1" id="wiz-enable-all">Enable All</button>
        <button class="btn btn-sm btn-outline-secondary" id="wiz-disable-all">Disable Optional</button>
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

    <div class="alert alert-success mt-4 mb-0 text-center">
        <i class="bi bi-rocket-takeoff me-2"></i>
        <strong>Ready to go!</strong> Click <strong>"Launch My HOA System"</strong> below to complete setup and start managing your community.
    </div>`;
};

// ── Collect Step Data ──────────────────────────────────────────────────────
App._wizardCollectStepData = function(step) {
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
            // Only send password if user typed a new one (not the masked placeholder)
            if (pass && pass !== '') data.smtp_pass = pass;
            break;
        }
        case 6:
            document.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                // Collect all toggles, including disabled dependents (save their off state)
                data[el.dataset.key] = el.checked ? '1' : '0';
            });
            // Ensure required modules stay on
            data.module_properties_enabled = '1';
            break;
        case 7:
            // No data to collect — just confirmation
            break;
    }
    return data;
};

// ── Validate Step Data ─────────────────────────────────────────────────────
App._wizardValidateStep = function(step, data) {
    switch (step) {
        case 1:
            if (!data.company_name) return 'Please enter your HOA / Subdivision name.';
            if (!data.hoa_contact_email) return 'Please enter a contact email address.';
            if (data.hoa_contact_email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.hoa_contact_email)) {
                return 'Please enter a valid email address.';
            }
            break;
        case 2:
            if (!data.hoa_billing_start_month || !data.hoa_billing_start_year
                || Number.parseInt(data.hoa_billing_start_year, 10) < 2000 || Number.parseInt(data.hoa_billing_start_year, 10) > 2100) {
                return 'Please set a valid HOA billing start month and year.';
            }
            if (!data.delinquency_unpaid_months_threshold || Number.parseInt(data.delinquency_unpaid_months_threshold, 10) < 1) {
                return 'Delinquency threshold must be at least 1 month.';
            }
            if (data.dues_billing_mode === 'per_sqm' && (!data.pesos_per_sqm || Number.parseFloat(data.pesos_per_sqm) <= 0)) {
                return 'Please enter a valid rate per square meter.';
            }
            if (data.dues_billing_mode === 'flat_rate' && (!data.flat_rate_amount || Number.parseFloat(data.flat_rate_amount) <= 0)) {
                return 'Please enter a valid flat rate amount.';
            }
            break;
        case 5: {
            const host = data.smtp_host || this.setupWizardState.settings.smtp_host || '';
            const user = data.smtp_user || this.setupWizardState.settings.smtp_user || '';
            // Allow skipping — these are validated on save, not blocking
            if (host && !user) return 'Please enter the SMTP username/email.';
            break;
        }
    }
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
    switch (step) {
        case 2:
            // Billing mode toggle
            container.querySelectorAll('input[name="wiz-billing-mode"]').forEach(radio => {
                radio.addEventListener('change', () => {
                    const isSqm = radio.value === 'per_sqm';
                    const sqmGroup = container.querySelector('#wiz-sqm-rate-group');
                    const flatGroup = container.querySelector('#wiz-flat-rate-group');
                    if (sqmGroup) sqmGroup.style.display = isSqm ? '' : 'none';
                    if (flatGroup) flatGroup.style.display = isSqm ? 'none' : '';
                    // Update card borders
                    radio.closest('.card')?.classList.add('border-success');
                    container.querySelectorAll('input[name="wiz-billing-mode"]').forEach(r => {
                        if (r !== radio) r.closest('.card')?.classList.remove('border-success');
                    });
                });
            });
            break;

        case 3:
            // Penalty toggle
            container.querySelector('#wiz-penalty-enabled')?.addEventListener('change', function() {
                const details = container.querySelector('#wiz-penalty-details');
                if (details) details.style.display = this.checked ? '' : 'none';
            });
            // Penalty type → suffix
            container.querySelector('#wiz-penalty-type')?.addEventListener('change', function() {
                const suffix = container.querySelector('#wiz-penalty-suffix');
                if (suffix) suffix.innerHTML = this.value === 'percentage' ? '%' : '&#8369;';
            });
            break;

        case 4:
            // Reminder toggle
            container.querySelector('#wiz-reminder-enabled')?.addEventListener('change', function() {
                const details = container.querySelector('#wiz-reminder-details');
                if (details) details.style.display = this.checked ? '' : 'none';
            });
            break;

        case 5:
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
                if (input.type === 'password') {
                    input.type = 'text';
                    icon.className = 'bi bi-eye-slash';
                } else {
                    input.type = 'password';
                    icon.className = 'bi bi-eye';
                }
            });

            // Test connection
            container.querySelector('#wiz-smtp-test-conn')?.addEventListener('click', () => this._wizardTestSmtp(container, false));

            // Send test email
            container.querySelector('#wiz-smtp-test-send')?.addEventListener('click', () => this._wizardTestSmtp(container, true));
            break;

        case 6:
            // Enable/disable all buttons
            container.querySelector('#wiz-enable-all')?.addEventListener('click', () => {
                // First enable parents, then dependents
                container.querySelectorAll('.wiz-module-toggle:not(:disabled), .wiz-feature-toggle').forEach(el => {
                    el.checked = true;
                    const card = el.closest('.card');
                    if (card) { card.classList.add('border-success'); card.classList.remove('opacity-50'); }
                });
                // Unlock dependent toggles whose parents are now enabled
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
                // Disable dependent toggles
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
            // Toggle card border on switch + handle dependency cascade
            container.querySelectorAll('.wiz-module-toggle, .wiz-feature-toggle').forEach(el => {
                el.addEventListener('change', function() {
                    const card = this.closest('.card');
                    if (card) card.classList.toggle('border-success', this.checked);

                    const myKey = this.dataset.key;
                    // If disabling a parent module, disable its dependents
                    if (!this.checked) {
                        container.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                            dep.checked = false;
                            dep.disabled = true;
                            const depCard = dep.closest('.card');
                            if (depCard) { depCard.classList.remove('border-success'); depCard.classList.add('opacity-50'); }
                        });
                    }
                    // If enabling a parent module, unlock (but don't auto-enable) its dependents
                    if (this.checked) {
                        container.querySelectorAll(`.wiz-module-toggle[data-requires="${myKey}"]`).forEach(dep => {
                            dep.disabled = false;
                            const depCard = dep.closest('.card');
                            if (depCard) depCard.classList.remove('opacity-50');
                        });
                    }
                });
            });
            break;
    }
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
    // Steps 1 and 2 are mandatory — cannot be skipped
    if (st.currentStep <= 2) {
        this.showNotification('This step is required and cannot be skipped. Please fill in the mandatory fields.', 'warning');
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
    if (st.saving) return;

    st.saving = true;
    const btn = container.querySelector('#wizard-launch');
    if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Launching...'; }

    const res = await this.api('complete_setup_wizard', {}, 'POST');

    st.saving = false;

    if (res?.status === 'success') {
        st.loaded = false;
        this.settings = null; // Force reload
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
