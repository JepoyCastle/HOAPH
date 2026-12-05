// Extracted from app.js on 2026-09-14. Do not re-merge.
/**
 * Settings page: profile/email/admin tabs, SOA coverage, health,
 * bond types, integrations, sessions, import, module settings,
 * SOA templates, reference data.
 */
/** The saved billing-month rule: 'prior' (default), 'current' or 'advance'. */
App._billingRuleValue = function () {
	const v = this.settings && this.settings.mod_billing_period_offset;
	return v === 'current' || v === 'advance' ? v : 'prior';
};

/** One plain sentence: which month's dues this HOA is billing right now under the chosen rule. */
App._billingRuleExample = function (rule) {
	const now = new Date();
	const shift = rule === 'advance' ? 1 : (rule === 'current' ? 0 : -1);
	const target = new Date(now.getFullYear(), now.getMonth() + shift, 1);
	const fmt = (d) => d.toLocaleString('en-US', { month: 'long', year: 'numeric' });
	return `Today is ${now.toLocaleString('en-US', { month: 'long', year: 'numeric' })}, so you are billing <strong>${fmt(target)}</strong> dues now.`;
};

App.renderSettings = async function (container, tabId = null) {
                if (!this.isModuleEnabled('settings')) return this.renderModuleDisabled(container, 'settings');
                if (!this.hasAccess('settings')) return this.renderAccessDenied(container);
                // Force-refresh settings from server when visiting Settings page
                const settingsData = await this.api('get_settings', {}, 'GET');
                if (settingsData && settingsData.settings) this.settings = settingsData.settings;
                if (!this.settings || typeof this.settings !== 'object') this.settings = {};
                this._soaTplLoaded = false;
                this._refDataLoaded = false;
                const monthOptions = Array.from({length: 12}, (_, i) => {
                    const month = i + 1;
                    const monthName = new Date(0, i).toLocaleString('en-US', {month: 'long'});
                    return `<option value="${month}">${monthName}</option>`;
                }).join('');
                const isSuperadmin = this.user.role === 'superadmin';
                const currentMonth = new Date().getMonth() + 1;
                const currentYear = new Date().getFullYear();

                container.innerHTML = `
                <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                    <h1 class="h3 mb-0"><i class="bi bi-gear-wide-connected me-2"></i>System Settings</h1>
                    <span class="badge bg-primary fs-6">${this.user.role.toUpperCase()}</span>
                </div>

                <!-- Settings Tabs Navigation -->
                <ul class="nav nav-tabs settings-tabs mb-3" id="settingsTab" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="profile-tab" data-bs-toggle="tab" data-bs-target="#tab-profile" type="button" role="tab">
                            <i class="bi bi-building me-1"></i><span class="d-none d-sm-inline">HOA Profile</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="billing-tab" data-bs-toggle="tab" data-bs-target="#tab-billing" type="button" role="tab">
                            <i class="bi bi-receipt me-1"></i><span class="d-none d-sm-inline">Billing & Fees</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="email-tab" data-bs-toggle="tab" data-bs-target="#tab-email" type="button" role="tab">
                            <i class="bi bi-envelope me-1"></i><span class="d-none d-sm-inline">Email & Legal</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="soatpl-tab" data-bs-toggle="tab" data-bs-target="#tab-soatpl" type="button" role="tab">
                            <i class="bi bi-file-earmark-ruled me-1"></i><span class="d-none d-sm-inline">SOA Templates</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="modules-tab" data-bs-toggle="tab" data-bs-target="#tab-modules" type="button" role="tab">
                            <i class="bi bi-grid-1x2 me-1"></i><span class="d-none d-sm-inline">Modules</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="refdata-tab" data-bs-toggle="tab" data-bs-target="#tab-refdata" type="button" role="tab">
                            <i class="bi bi-database me-1"></i><span class="d-none d-sm-inline">Reference Data</span>
                        </button>
                    </li>
                    ${isSuperadmin ? `
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="integrations-tab" data-bs-toggle="tab" data-bs-target="#tab-integrations" type="button" role="tab">
                            <i class="bi bi-plug me-1"></i><span class="d-none d-sm-inline">Integrations</span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="admin-tab" data-bs-toggle="tab" data-bs-target="#tab-admin" type="button" role="tab">
                            <i class="bi bi-wrench-adjustable me-1"></i><span class="d-none d-sm-inline">Admin Tools</span>
                        </button>
                    </li>
                    ` : ''}
                </ul>

                <!-- Tab Content -->
                <div class="tab-content" id="settingsTabContent">

                    <!-- ==================== HOA PROFILE TAB ==================== -->
                    <div class="tab-pane fade show active" id="tab-profile" role="tabpanel">
                        <div class="card">
                            <div class="card-header"><strong><i class="bi bi-building me-1"></i> HOA Profile</strong></div>
                            <form id="settings-form" class="card-body">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <label class="form-label">Company Name</label>
                                        <input type="text" class="form-control" name="company_name" value="${this.settings.company_name || ''}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Website Title</label>
                                        <input type="text" class="form-control" name="website_title" value="${this.settings.website_title || ''}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">TIN ID</label>
                                        <input type="text" class="form-control" name="tin_id" value="${this.settings.tin_id || ''}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">HOA Billing Start Date</label>
                                        <div class="form-control bg-light text-muted" style="pointer-events:none;">
                                            ${(() => {
                                                const m = parseInt(this.settings.hoa_billing_start_month || 0);
                                                const y = parseInt(this.settings.hoa_billing_start_year || 0);
                                                if (m && y) { return new Date(y, m - 1).toLocaleString('en-US', { month: 'long', year: 'numeric' }); }
                                                return '<em>Not set</em>';
                                            })()}
                                        </div>
                                        <small class="text-muted">Set during onboarding. No arrears are generated before this date.</small>
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label">Property cap</label>
                                        <p class="form-text mb-0">There is no limit on properties. You pay 5 pesos for each property in your registry, each month, after the free trial. See Billing at hoaph.site.</p>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">HOA Address</label>
                                        <input type="text" class="form-control" name="hoa_address" value="${this.settings.hoa_address || ''}" placeholder="Brgy. ..., City, Province">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">HOA Phone Number</label>
                                        <input type="text" class="form-control" name="hoa_phone" value="${this.settings.hoa_phone || ''}" placeholder="(xxx) xxx-xxxx">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Company Logo</label>
                                        <input type="file" class="form-control" name="logo" accept="image/*" id="logo-file-input">
                                        <div class="mt-2" id="logo-file-preview-container">
                                            ${this.settings.logo ? `<img src="${this.settings.logo}" alt="Logo Preview" style="max-height:80px;border:1px solid #dee2e6;border-radius:6px;padding:4px;background:#fff;">` : '<span class="text-muted small">No logo uploaded</span>'}
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Session Timeout (minutes)</label>
                                        <input type="number" class="form-control" name="session_timeout_minutes" value="${this.settings.session_timeout_minutes || '30'}">
                                    </div>
                                </div>
                                <div class="mt-4">
                                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save Profile</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- ==================== BILLING & FEES TAB ==================== -->
                    <div class="tab-pane fade" id="tab-billing" role="tabpanel">
                        <div class="row g-3">
                            <!-- Dues & Fees Configuration -->
                            <div class="col-12">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-currency-exchange me-1"></i> Dues & Fees</strong></div>
                                    <div class="card-body">
                                        <div class="alert alert-info d-flex align-items-start gap-2 mb-3" role="alert">
                                            <i class="bi bi-info-circle-fill fs-5 mt-1" aria-hidden="true"></i>
                                            <div>
                                                <strong>Rates managed in Products & Services.</strong>
                                                Dues rates, billing mode, fees, and bond amounts are now configured in the
                                                <a href="#/products_services" class="alert-link">Products & Services catalog</a>.
                                            </div>
                                        </div>
                                        <div class="row g-3">
                                            <div class="col-md-4">
                                                <div class="form-check form-switch mt-1">
                                                    <input class="form-check-input" type="checkbox" id="billing-prorate" ${(this.settings.prorate_first_month ?? '0') === '1' ? 'checked' : ''}>
                                                    <label class="form-check-label" for="billing-prorate">
                                                        <i class="bi bi-pie-chart me-1"></i>Pro-rate First Month
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                        <hr>
                                        <h6 class="mt-2"><i class="bi bi-calendar2-check me-1"></i> Which month are dues billed for?</h6>
                                        <p class="text-muted small mb-2" id="billing-rule-help">Choose the rule your HOA follows. It decides which months of dues a lot owes today, both for the monthly run and when you add a lot or save an owner's acceptance date. Dues already billed do not change.</p>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="billing_period_offset" id="billing_rule_prior" value="prior" ${this._billingRuleValue() === 'prior' ? 'checked' : ''} ${isSuperadmin ? '' : 'disabled'}>
                                            <label class="form-check-label" for="billing_rule_prior"><strong>The month after</strong> — November dues are billed in December <span class="badge bg-success">Default</span></label>
                                        </div>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="billing_period_offset" id="billing_rule_current" value="current" ${this._billingRuleValue() === 'current' ? 'checked' : ''} ${isSuperadmin ? '' : 'disabled'}>
                                            <label class="form-check-label" for="billing_rule_current"><strong>The same month</strong> — November dues are billed in November</label>
                                        </div>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="billing_period_offset" id="billing_rule_advance" value="advance" ${this._billingRuleValue() === 'advance' ? 'checked' : ''} ${isSuperadmin ? '' : 'disabled'}>
                                            <label class="form-check-label" for="billing_rule_advance"><strong>The month before</strong> — November dues are billed in October</label>
                                        </div>
                                        <p class="small mb-0 mt-1" id="billing-rule-example" aria-live="polite">${this._billingRuleExample(this._billingRuleValue())}</p>
                                        <hr>
                                        <h6 class="mt-2"><i class="bi bi-receipt me-1"></i> ESOA Generation Mode</h6>
                                        <p class="text-muted small mb-2">How monthly arrears are generated when an admin logs in on the 16th or later.</p>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="esoa_generation_mode" id="esoa_mode_auto" value="automatic" ${(!this.settings.esoa_generation_mode || this.settings.esoa_generation_mode === 'automatic') ? 'checked' : ''}>
                                            <label class="form-check-label" for="esoa_mode_auto"><strong>Automatic</strong> \u2014 Generate arrears + send SOA emails <span class="badge bg-success">Default</span></label>
                                        </div>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="esoa_generation_mode" id="esoa_mode_generate_only" value="generate_only" ${this.settings.esoa_generation_mode === 'generate_only' ? 'checked' : ''}>
                                            <label class="form-check-label" for="esoa_mode_generate_only"><strong>Generate Only</strong> \u2014 Auto-generate arrears, no emails</label>
                                        </div>
                                        <div class="form-check mb-1">
                                            <input class="form-check-input" type="radio" name="esoa_generation_mode" id="esoa_mode_manual" value="manual" ${this.settings.esoa_generation_mode === 'manual' ? 'checked' : ''}>
                                            <label class="form-check-label" for="esoa_mode_manual"><strong>Fully Manual</strong> \u2014 No auto-generation or emails</label>
                                        </div>
                                        <hr>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="billing-payment-terms-gs" ${this.settings.payment_terms_good_standing === '1' ? 'checked' : ''}>
                                            <label class="form-check-label" for="billing-payment-terms-gs"><strong>Count "On Terms" as Good Standing</strong></label>
                                            <p class="text-muted small mb-0">Homeowners on payment terms appear as Good Standing instead of Delinquent.</p>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-primary btn-sm" id="save-billing-general-btn"><i class="bi bi-check-lg me-1"></i>Save Dues & Fees</button>
                                            <span class="text-muted small" id="billing-general-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <!-- ==================== AUTOMATION SETTINGS ==================== -->
                            <div class="col-12">
                                <div class="card border-primary">
                                    <div class="card-header bg-primary bg-opacity-10"><strong><i class="bi bi-gear-wide-connected me-1"></i> Payment Automation</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Controls what happens automatically when payments are created, edited, or deleted. These run instantly \u2014 no manual action needed.</p>
                                        <div class="row g-3">
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input automation-toggle" type="checkbox" id="auto_recalculate_arrears" data-key="auto_recalculate_arrears" ${(this.settings.auto_recalculate_arrears ?? '1') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="auto_recalculate_arrears">
                                                                <i class="bi bi-arrow-repeat text-primary me-1"></i>Auto-Recalculate Arrears
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">Automatically recalculates which arrears months are paid/unpaid for the affected property after every payment change.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input automation-toggle" type="checkbox" id="auto_normalize_arrears" data-key="auto_normalize_arrears" ${(this.settings.auto_normalize_arrears ?? '1') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="auto_normalize_arrears">
                                                                <i class="bi bi-check2-circle text-success me-1"></i>Auto-Normalize Statuses
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">Cross-checks arrears statuses against the payment ledger and fixes any mismatches. Replaces the manual "Audit & Normalize" button.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input automation-toggle" type="checkbox" id="auto_gap_fill" data-key="auto_gap_fill" ${(this.settings.auto_gap_fill ?? '0') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="auto_gap_fill">
                                                                <i class="bi bi-calendar-plus text-warning me-1"></i>Auto-Fill Arrears Gaps
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">If a property has missing arrears months between their acceptance date and the current billing period, auto-generates the missing entries.</p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-primary btn-sm" id="save-automation-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Automation Settings</button>
                                            <span class="text-muted small" id="automation-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-calendar-range me-1"></i> SOA Billing Period Settings</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Controls when the billing period rolls over each month. On days 1 through the cutoff day, the SOA shows the <strong>previous month's</strong> dues. From the day after the cutoff onward, it shows the <strong>current month's</strong> dues. The payment window closes on the cutoff day.</p>
                                        <form id="soa-cutoff-form">
                                            <div class="row g-3">
                                                <div class="col-sm-6 col-md-4">
                                                    <label for="soa-cutoff-day-input" class="form-label fw-semibold">Cutoff Day <span class="text-muted fw-normal">(1\u201331)</span></label>
                                                    <input type="number" id="soa-cutoff-day-input" name="soa_cutoff_day" class="form-control" min="1" max="31" value="${parseInt(this.settings.soa_cutoff_day) || 17}">
                                                    <div class="form-text">Default <strong>17</strong>. If the day exceeds a month's length, fires on the last day of that month.</div>
                                                </div>
                                                <div class="col-sm-6 col-md-4">
                                                    <label for="soa-cutoff-time-input" class="form-label fw-semibold">Generation Time</label>
                                                    <select id="soa-cutoff-time-input" name="soa_cutoff_time" class="form-select">
                                                        ${(() => { const cur = this.settings.soa_cutoff_time || '00:00'; let opts = ''; for (let h=0;h<24;h++) { for (let m=0;m<60;m+=30) { const v = String(h).padStart(2,'0')+':'+String(m).padStart(2,'0'); const ampm = h===0?'12':(h>12?h-12:h); const suf = h<12?'AM':'PM'; const label = ampm+':'+ String(m).padStart(2,'0')+' '+suf; opts += '<option value="'+v+'"'+(v===cur?' selected':'')+'>'+label+'</option>'; } } return opts; })()}
                                                    </select>
                                                    <div class="form-text">Time on the cutoff day the event fires.</div>
                                                </div>
                                            </div>
                                            <div class="mt-3 d-flex align-items-center gap-2">
                                                <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Save &amp; Apply</button>
                                                <span class="text-muted small" id="event-apply-status"></span>
                                            </div>
                                            <div class="alert alert-success small mt-3 mb-0" id="event-apply-result" style="display:none;"></div>
                                        </form>
                                    </div>
                                </div>
                            </div>

                            <!-- Billing Automation (Cron) Settings -->
                            <div class="col-12">
                                <div class="card border-warning">
                                    <div class="card-header bg-warning bg-opacity-10"><strong><i class="bi bi-clock-history me-1"></i> Billing Automation (Cron)</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Controls the daily automated billing cron job that generates dues, flags overdue accounts, and sends email reminders.</p>
                                        <div class="row g-3">
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input" type="checkbox" id="cron_billing_enabled" ${(this.settings.cron_billing_enabled ?? '1') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="cron_billing_enabled">
                                                                <i class="bi bi-play-circle text-success me-1"></i>Enable Cron Billing
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">Master switch for the daily billing cron. When off, the cron still runs but skips all operations.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input" type="checkbox" id="overdue_reminder_enabled" ${(this.settings.overdue_reminder_enabled ?? '1') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="overdue_reminder_enabled">
                                                                <i class="bi bi-envelope-exclamation text-warning me-1"></i>Email Reminders
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">Send overdue payment reminder emails with SOA attachment to delinquent homeowners (4+ months unpaid).</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-calendar-event text-primary me-1"></i>Reminder Day of Month</label>
                                                        <select id="overdue_reminder_day" class="form-select">
                                                            ${Array.from({length: 28}, (_, i) => {
                                                                const d = i + 1;
                                                                const sel = d === parseInt(this.settings.overdue_reminder_day || '1') ? 'selected' : '';
                                                                const suffix = (d % 100 >= 11 && d % 100 <= 13) ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[d % 10] || 'th');
                                                                return '<option value="' + d + '" ' + sel + '>' + d + suffix + '</option>';
                                                            }).join('')}
                                                        </select>
                                                        <p class="text-muted small mt-1 mb-0">Day of the month when reminder emails are sent. Only 1 reminder per property per month.</p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-warning btn-sm" id="save-billing-cron-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Billing Automation Settings</button>
                                            <span class="text-muted small" id="billing-cron-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Payment Term Reminders -->
                            <div class="col-12">
                                <div class="card border-success">
                                    <div class="card-header bg-success bg-opacity-10"><strong><i class="bi bi-calendar-check me-1"></i> Payment Term Reminders</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Homeowners on payment arrangements receive an email when a term is created and ahead of each periodic payment due date.</p>
                                        <div class="row g-3">
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-bell text-success me-1"></i>Remind Days Before Due</label>
                                                        <input type="number" class="form-control" id="payment_term_reminder_days" value="${this.settings.payment_term_reminder_days || '7'}" min="1" max="30">
                                                        <p class="text-muted small mt-1 mb-0">How many days before each payment due date to send the reminder email. Default: 7 days.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-8">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3 d-flex flex-column justify-content-center">
                                                        <p class="small mb-2"><i class="bi bi-info-circle text-primary me-1"></i><strong>How it works:</strong></p>
                                                        <ul class="small mb-2 ps-3">
                                                            <li>When a payment term is <strong>created</strong>, the homeowner receives an immediate email with the arrangement details.</li>
                                                            <li>Before each periodic payment (Quarterly, Semi-Annual, Annual, or Custom interval), a <strong>reminder email</strong> is sent within the configured look-ahead window.</li>
                                                            <li>Each reminder is sent only once per due date to avoid duplicates.</li>
                                                        </ul>
                                                        <div class="d-flex align-items-center gap-2">
                                                            <button class="btn btn-success btn-sm" id="check-term-reminders-btn"><i class="bi bi-send me-1"></i>Check & Send Due Reminders Now</button>
                                                            <button class="btn btn-outline-success btn-sm" id="save-term-reminder-settings-btn"><i class="bi bi-check-lg me-1"></i>Save</button>
                                                            <span class="text-muted small" id="term-reminder-status"></span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Recurring Invoice Auto-Generation -->
                            <div class="col-12">
                                <div class="card border-info">
                                    <div class="card-header bg-info bg-opacity-10"><strong><i class="bi bi-arrow-repeat me-1"></i> Recurring Invoice Auto-Generation</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Automatically generate invoices for recurring products/services (e.g. Monthly Dues). Runs as part of the daily billing cron. Products must be marked as "Recurring" in the Products &amp; Services catalog.</p>
                                        <div class="row g-3">
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input" type="checkbox" id="recurring_invoices_enabled" ${(this.settings.recurring_invoices_enabled ?? '0') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="recurring_invoices_enabled">
                                                                <i class="bi bi-arrow-repeat text-info me-1"></i>Enable Recurring Invoices
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">When enabled, the cron will auto-generate invoices for all active recurring products on the configured day.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-calendar-event text-primary me-1"></i>Generation Day of Month</label>
                                                        <select id="recurring_invoice_day" class="form-select">
                                                            ${Array.from({length: 28}, (_, i) => {
                                                                const d = i + 1;
                                                                const sel = d === parseInt(this.settings.recurring_invoice_day || '1') ? 'selected' : '';
                                                                const suffix = (d % 100 >= 11 && d % 100 <= 13) ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[d % 10] || 'th');
                                                                return '<option value="' + d + '" ' + sel + '>' + d + suffix + '</option>';
                                                            }).join('')}
                                                        </select>
                                                        <p class="text-muted small mt-1 mb-0">Day of the month when recurring invoices are generated. For quarterly/semi-annual/annual products, generation only occurs in the applicable start month.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-4">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-tag text-success me-1"></i>Invoice Initial Status</label>
                                                        <select id="recurring_invoice_status" class="form-select">
                                                            <option value="sent" ${(this.settings.recurring_invoice_status || 'sent') === 'sent' ? 'selected' : ''}>Sent (ready for payment)</option>
                                                            <option value="draft" ${this.settings.recurring_invoice_status === 'draft' ? 'selected' : ''}>Draft (needs review first)</option>
                                                        </select>
                                                        <p class="text-muted small mt-1 mb-0">Status assigned to auto-generated invoices. "Sent" means immediately billable; "Draft" requires manual review.</p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-info btn-sm text-white" id="save-recurring-invoice-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Recurring Invoice Settings</button>
                                            <span class="text-muted small" id="recurring-invoice-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Invoice history preference (mirrors Invoices page) -->
                            <div class="col-12" id="invoice-history-pref-card">
                                <div class="card border-secondary">
                                    <div class="card-header"><strong><i class="bi bi-clock-history me-1"></i> Historical payments &amp; invoices</strong></div>
                                    <div class="card-body">
                                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                                            <p class="text-muted small mb-0">Arrears + FIFO stay the billing source of truth. Choose how this HOA treats invoice records for past payments. Same controls live on the Invoices page.</p>
                                            <span class="badge text-bg-light border" id="inv-hist-mode-badge">Loading…</span>
                                        </div>
                                        <div class="row g-2" id="inv-hist-options">
                                            <div class="col-md-4">
                                                <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                                                    <input type="radio" name="inv-hist-mode" value="from_now_on" class="form-check-input me-2">
                                                    <strong>Recommended — from now on</strong>
                                                    <div class="small text-muted mt-1">New charges/payments create invoice links going forward. Leave past payments on the arrears ledger only.</div>
                                                </label>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                                                    <input type="radio" name="inv-hist-mode" value="leave_as_is" class="form-check-input me-2">
                                                    <strong>Leave historical as-is</strong>
                                                    <div class="small text-muted mt-1">Do not map or rewrite past payments onto invoices. Forward dual-write still applies for new activity.</div>
                                                </label>
                                            </div>
                                            <div class="col-md-4">
                                                <label class="border rounded p-3 h-100 w-100 d-block" style="cursor:pointer">
                                                    <input type="radio" name="inv-hist-mode" value="backfill" class="form-check-input me-2">
                                                    <strong>Best-effort backfill</strong>
                                                    <div class="small text-muted mt-1">Create missing invoice docs and estimate how past monthly dues payments map to them (FIFO). Preview before applying.</div>
                                                </label>
                                            </div>
                                        </div>
                                        <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
                                            <button type="button" class="btn btn-sm btn-primary" id="btn-save-inv-hist-mode"><i class="bi bi-check-lg me-1"></i>Save preference</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="btn-preview-inv-hist-backfill"><i class="bi bi-eye me-1"></i>Preview backfill</button>
                                            <button type="button" class="btn btn-sm btn-warning d-none" id="btn-apply-inv-hist-backfill"><i class="bi bi-lightning me-1"></i>Apply backfill</button>
                                            <span class="small text-muted" id="inv-hist-status"></span>
                                        </div>
                                        <pre class="small bg-light border rounded p-2 mt-2 mb-0 d-none" id="inv-hist-preview" style="max-height:180px;overflow:auto"></pre>
                                    </div>
                                </div>
                            </div>

                            <!-- Late Penalty Settings -->
                            <div class="col-12">
                                <div class="card border-danger">
                                    <div class="card-header bg-danger bg-opacity-10"><strong><i class="bi bi-exclamation-triangle me-1"></i> Late Penalty Settings</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Automatically charge a penalty fee to homeowners with unpaid dues past the grace period. Run daily by the billing cron (Step 4).</p>
                                        <div class="row g-3">
                                            <div class="col-lg-3">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <div class="form-check form-switch mb-2">
                                                            <input class="form-check-input" type="checkbox" id="penalty_enabled" ${(this.settings.penalty_enabled ?? '0') === '1' ? 'checked' : ''}>
                                                            <label class="form-check-label fw-bold" for="penalty_enabled">
                                                                <i class="bi bi-exclamation-triangle text-danger me-1"></i>Enable Late Penalties
                                                            </label>
                                                        </div>
                                                        <p class="text-muted small mb-0">Master switch. When enabled, the daily cron will apply penalty charges to eligible delinquent accounts.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-3">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-calculator text-danger me-1"></i>Penalty Type</label>
                                                        <div class="form-check">
                                                            <input class="form-check-input" type="radio" name="penalty_type" id="penalty_type_pct" value="percentage" ${(this.settings.penalty_type ?? 'percentage') === 'percentage' ? 'checked' : ''}>
                                                            <label class="form-check-label" for="penalty_type_pct">Percentage of unpaid dues</label>
                                                        </div>
                                                        <div class="form-check mt-1">
                                                            <input class="form-check-input" type="radio" name="penalty_type" id="penalty_type_fixed" value="fixed" ${(this.settings.penalty_type ?? '') === 'fixed' ? 'checked' : ''}>
                                                            <label class="form-check-label" for="penalty_type_fixed">Fixed amount per month</label>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-3">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-percent text-danger me-1"></i>Rate</label>
                                                        <div class="input-group input-group-sm">
                                                            <input type="number" id="penalty_rate" class="form-control" value="${this.settings.penalty_rate ?? '2.00'}" min="0" step="0.01" max="100">
                                                            <span class="input-group-text" id="penalty-rate-unit">${(this.settings.penalty_type ?? 'percentage') === 'percentage' ? '%' : '₱'}</span>
                                                        </div>
                                                        <p class="text-muted small mt-1 mb-0">Applied monthly to total unpaid dues balance.</p>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-lg-3">
                                                <div class="card h-100 border-0 bg-light">
                                                    <div class="card-body py-3">
                                                        <label class="form-label fw-bold mb-2"><i class="bi bi-hourglass-split text-warning me-1"></i>Grace Period</label>
                                                        <div class="input-group input-group-sm">
                                                            <input type="number" id="penalty_grace_days" class="form-control" value="${this.settings.penalty_grace_days ?? '30'}" min="0" max="365">
                                                            <span class="input-group-text">days</span>
                                                        </div>
                                                        <p class="text-muted small mt-1 mb-0">Days after billing month end before penalty applies.</p>
                                                        <label class="form-label fw-bold mt-2 mb-1"><i class="bi bi-shield me-1"></i>Penalty ceiling</label>
                                                        <div class="input-group input-group-sm">
                                                            <input type="number" id="penalty_cap_pct" class="form-control" value="${this.settings.penalty_cap_pct ?? '0'}" min="0" max="100" step="1">
                                                            <span class="input-group-text">% of dues</span>
                                                        </div>
                                                        <p class="text-muted small mt-1 mb-0">Stop the penalty once it reaches this percent of the original charge. 0 means no ceiling.</p>
                                                        <label class="form-label fw-bold mt-2 mb-1"><i class="bi bi-calendar-event me-1"></i>Trigger Day</label>
                                                        <div class="input-group input-group-sm">
                                                            <input type="number" id="penalty_trigger_day" class="form-control" value="${this.settings.penalty_trigger_day ?? '1'}" min="1" max="28">
                                                            <span class="input-group-text">of month</span>
                                                        </div>
                                                        <p class="text-muted small mt-1 mb-0">Day of month when penalties are auto-generated.</p>
                                                        <label class="form-label fw-bold mt-2 mb-1"><i class="bi bi-calculator me-1"></i>Compounding</label>
                                                        <select id="penalty_compounding" class="form-select form-select-sm">
                                                            <option value="simple" ${(this.settings.penalty_compounding ?? 'simple') === 'simple' ? 'selected' : ''}>Simple (% of dues only)</option>
                                                            <option value="compound" ${(this.settings.penalty_compounding ?? 'simple') === 'compound' ? 'selected' : ''}>Compound (% of dues + penalties)</option>
                                                        </select>
                                                        <p class="text-muted small mt-1 mb-0">How recurring penalties are calculated.</p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-danger btn-sm" id="save-penalty-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Penalty Settings</button>
                                            <span class="text-muted small" id="penalty-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                        </div>
                    </div>

                    <!-- ==================== EMAIL & LEGAL TAB ==================== -->
                    <div class="tab-pane fade" id="tab-email" role="tabpanel">
                        <div class="row g-3">
                            <div class="col-12">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-envelope-at me-1"></i> Email (SMTP) Settings</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Credentials used to send emails (SOAs, notices). For Gmail, use an <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">App Password</a>.</p>
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="form-label">SMTP Host</label>
                                                <input type="text" class="form-control" id="smtp-host" value="${this.settings.smtp_host || ''}" placeholder="smtp.gmail.com">
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label">SMTP Port</label>
                                                <input type="number" class="form-control" id="smtp-port" value="${this.settings.smtp_port || ''}" placeholder="587">
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label">Encryption</label>
                                                <select class="form-select" id="smtp-secure">
                                                    <option value="tls" ${this.settings.smtp_secure === 'tls' ? 'selected' : ''}>TLS</option>
                                                    <option value="ssl" ${this.settings.smtp_secure === 'ssl' ? 'selected' : ''}>SSL</option>
                                                </select>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">SMTP Username</label>
                                                <input type="email" class="form-control" id="smtp-user" value="${this.settings.smtp_user || ''}" placeholder="your-email@gmail.com">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">SMTP Password</label>
                                                <input type="password" class="form-control" id="smtp-pass" value="" autocomplete="new-password" placeholder="${this.settings.smtp_pass_configured === '1' ? 'Saved — enter a new password to change' : 'App-Specific Password'}">
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-primary btn-sm" id="save-smtp-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Email Settings</button>
                                            <span class="text-muted small" id="smtp-save-status"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-12">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-shield-check me-1"></i> Legal Templates</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small mb-3">Legal notices and disclaimers used in SOA PDFs, delinquency letters, and email communications.</p>
                                        <div class="row g-3">
                                            <div class="col-lg-6">
                                                <label class="form-label"><i class="bi bi-file-earmark-text me-1"></i>SOA Disclaimer</label>
                                                <textarea class="form-control" name="legal_soa_disclaimer" rows="4" placeholder="Disclaimer text shown at the bottom of SOA PDFs...">${this.settings.legal_soa_disclaimer || ''}</textarea>
                                                <small class="text-muted">Appears at the footer of every Statement of Account PDF.</small>
                                            </div>
                                            <div class="col-lg-6">
                                                <label class="form-label"><i class="bi bi-exclamation-triangle me-1"></i>Delinquency Notice</label>
                                                <textarea class="form-control" name="legal_delinquency_notice" rows="4" placeholder="Notice text inserted into delinquency letters...">${this.settings.legal_delinquency_notice || ''}</textarea>
                                                <small class="text-muted">Inserted into delinquency notice letters after the balance summary.</small>
                                            </div>
                                            <div class="col-lg-6">
                                                <label class="form-label"><i class="bi bi-envelope-check me-1"></i>Email Confidentiality</label>
                                                <textarea class="form-control" name="legal_email_confidentiality" rows="4" placeholder="Confidentiality notice for emails...">${this.settings.legal_email_confidentiality || ''}</textarea>
                                                <small class="text-muted">Confidentiality notice shown in all outgoing email footers.</small>
                                            </div>
                                            <div class="col-lg-6">
                                                <label class="form-label"><i class="bi bi-lock me-1"></i>Data Privacy Notice (DPA)</label>
                                                <textarea class="form-control" name="legal_dpa_notice" rows="4" placeholder="Data Privacy Act compliance notice...">${this.settings.legal_dpa_notice || ''}</textarea>
                                                <small class="text-muted">RA 10173 compliance notice shown in email footers.</small>
                                            </div>
                                        </div>
                                        <div class="mt-3 d-flex align-items-center gap-2">
                                            <button class="btn btn-primary btn-sm" id="save-legal-settings-btn"><i class="bi bi-check-lg me-1"></i>Save Legal Templates</button>
                                            <span id="legal-save-status" class="small"></span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== MODULES TAB ==================== -->
                    <div class="tab-pane fade" id="tab-modules" role="tabpanel">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h5 class="mb-1"><i class="bi bi-grid-1x2 me-2"></i>Module Settings</h5>
                                <p class="text-muted small mb-0">Configure preferences and behavior for each system module.</p>
                            </div>
                            <button class="btn btn-primary btn-sm" id="save-all-module-settings-btn"><i class="bi bi-check-lg me-1"></i>Save All Settings</button>
                        </div>
                        <div id="module-settings-container" class="row g-3"></div>
                    </div>

                    <!-- ==================== SOA TEMPLATES TAB ==================== -->
                    <div class="tab-pane fade" id="tab-soatpl" role="tabpanel">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h5 class="mb-1"><i class="bi bi-file-earmark-ruled me-2"></i>SOA Templates</h5>
                                <p class="text-muted small mb-0">Customise the header, payment note, and reminders shown on Statement of Account PDFs.</p>
                            </div>
                        </div>

                        <!-- SOA Header — association identity (subdivision name + address) -->
                        <div class="card mb-3">
                            <div class="card-header py-2"><strong><i class="bi bi-building me-1"></i> SOA Header — Association Identity</strong>
                                <small class="text-muted ms-2">The subdivision name &amp; address printed at the top of every SOA PDF.</small>
                            </div>
                            <div class="card-body">
                                <fieldset ${this.hasAccess('settings_edit') ? '' : 'disabled'}>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold" for="soa-hdr-name">Association / Subdivision Name</label>
                                            <input type="text" class="form-control form-control-sm" id="soa-hdr-name" maxlength="60" value="${this.sanitizeHTML(this.settings.company_name || '')}">
                                            <div class="d-flex justify-content-between"><small class="text-muted">Bold line at the very top of the SOA.</small><small class="text-muted" id="soa-hdr-name-count">0/60</small></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold" for="soa-hdr-address">Address</label>
                                            <input type="text" class="form-control form-control-sm" id="soa-hdr-address" maxlength="90" value="${this.sanitizeHTML(this.settings.hoa_address || '')}" placeholder="e.g. La Belle Subdivision, Brgy. ..., City, Province">
                                            <div class="d-flex justify-content-between"><small class="text-muted">The line just under the name.</small><small class="text-muted" id="soa-hdr-address-count">0/90</small></div>
                                        </div>
                                    </div>
                                </fieldset>
                                <div class="alert alert-light border small d-flex align-items-start gap-2 mt-3 mb-0">
                                    <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
                                    <div>This is your organisation's identity used across the system (also editable under <strong>HOA Profile</strong>). The logo is uploaded in <strong>HOA Profile</strong> and now prints at a fixed size on the SOA.</div>
                                </div>
                                ${this.hasAccess('settings_edit') ? `
                                <div class="mt-3 d-flex align-items-center gap-2">
                                    <button class="btn btn-primary btn-sm" id="save-soa-header-btn"><i class="bi bi-check-lg me-1"></i>Save SOA Header</button>
                                    <span class="text-muted small" id="soa-header-save-status"></span>
                                </div>` : ''}
                            </div>
                        </div>

                        <div id="soa-tpl-container">
                            <div class="text-center p-5 text-muted" id="soa-tpl-loading">
                                <div class="spinner-border mb-2" role="status"><span class="visually-hidden">Loading templates…</span></div>
                                <p class="mb-0">Loading SOA templates…</p>
                            </div>
                        </div>
                    </div>

                    <!-- ==================== REFERENCE DATA TAB ==================== -->
                    <div class="tab-pane fade" id="tab-refdata" role="tabpanel">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <div>
                                <h5 class="mb-1"><i class="bi bi-database me-2"></i>Reference Data</h5>
                                <p class="text-muted small mb-0">Manage dropdown values, categories, and lookup data used across the system.</p>
                            </div>
                            <div class="d-flex gap-2">
                                <input type="text" class="form-control form-control-sm" id="refdata-search" placeholder="Search categories..." style="width:220px">
                                ${isSuperadmin ? '<button class="btn btn-primary btn-sm" id="add-refdata-category-btn"><i class="bi bi-plus-circle me-1"></i>New Category</button>' : ''}
                            </div>
                        </div>
                        <div id="refdata-container"></div>
                    </div>

                    ${isSuperadmin ? `
                    <!-- ==================== INTEGRATIONS TAB ==================== -->
                    <div class="tab-pane fade" id="tab-integrations" role="tabpanel">
                        <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                            <div>
                                <h5 class="mb-1"><i class="bi bi-plug me-1"></i>Integrations &amp; API Keys</h5>
                                <p class="text-muted small mb-0">Securely store and update credentials for third-party services. Secret keys are encrypted at rest and are never displayed again once saved.</p>
                            </div>
                            <button class="btn btn-sm btn-outline-secondary" id="integrations-refresh-btn"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                        </div>
                        <div id="integrations-health-grid" class="row g-2 mb-3"></div>
                        <div id="integrations-cards"></div>
                    </div>

                    <!-- ==================== ADMIN TOOLS TAB ==================== -->
                    <div class="tab-pane fade" id="tab-admin" role="tabpanel">
                        <ul class="nav nav-pills mb-3" id="adminToolsTabs">
                            <li class="nav-item">
                                <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#admin-soa" type="button">
                                    <i class="bi bi-clipboard2-pulse me-1"></i>SOA Management
                                </button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#admin-import" type="button">
                                    <i class="bi bi-cloud-upload me-1"></i>Import
                                </button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#admin-tools" type="button">
                                    <i class="bi bi-database-gear me-1"></i>System Overview
                                </button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link" data-bs-toggle="pill" data-bs-target="#admin-health" type="button">
                                    <i class="bi bi-heart-pulse me-1"></i>Data Health
                                </button>
                            </li>
                            <li class="nav-item">
                                <button class="nav-link" id="admin-sessions-pill" data-bs-toggle="pill" data-bs-target="#admin-sessions" type="button">
                                    <i class="bi bi-people me-1"></i>Sessions &amp; Activity
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <!-- SOA Management -->
                            <div class="tab-pane fade show active" id="admin-soa">
                                <div class="card mb-3">
                                    <div class="card-header"><strong><i class="bi bi-clipboard2-pulse me-1"></i> SOA Coverage Report</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small">View which properties have arrears generated for a specific period and which are missing.</p>
                                        <div class="row g-2 align-items-end mb-3">
                                            <div class="col-md-3">
                                                <label for="soa-report-month" class="form-label">Month</label>
                                                <select id="soa-report-month" class="form-select">${monthOptions}</select>
                                            </div>
                                            <div class="col-md-3">
                                                <label for="soa-report-year" class="form-label">Year</label>
                                                <input type="number" id="soa-report-year" class="form-control" value="${currentYear}">
                                            </div>
                                            <div class="col-md-3">
                                                <button id="run-soa-coverage-btn" class="btn btn-primary w-100"><i class="bi bi-search me-1"></i>Run Report</button>
                                            </div>
                                            <div class="col-md-3">
                                                <button id="export-soa-coverage-btn" class="btn btn-outline-secondary w-100" disabled><i class="bi bi-download me-1"></i>Export CSV</button>
                                            </div>
                                        </div>
                                        <div class="row g-2 mb-3" id="soa-coverage-summary" style="display:none;">
                                            <div class="col-6 col-md-3">
                                                <div class="card text-center bg-primary text-white">
                                                    <div class="card-body py-2">
                                                        <div class="fs-4 fw-bold" id="soa-total-props">0</div>
                                                        <small>Total Properties</small>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <div class="card text-center bg-success text-white">
                                                    <div class="card-body py-2">
                                                        <div class="fs-4 fw-bold" id="soa-with-arrear">0</div>
                                                        <small>With Arrears</small>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <div class="card text-center bg-warning">
                                                    <div class="card-body py-2">
                                                        <div class="fs-4 fw-bold" id="soa-without-arrear">0</div>
                                                        <small>Missing Arrears</small>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <div class="card text-center bg-secondary text-white">
                                                    <div class="card-body py-2">
                                                        <div class="fs-4 fw-bold" id="soa-ineligible">0</div>
                                                        <small>Ineligible</small>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div id="soa-coverage-results" style="display:none;">
                                            <ul class="nav nav-pills mb-3" id="soaCoverageTabs">
                                                <li class="nav-item">
                                                    <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#soa-with-list" type="button">
                                                        <i class="bi bi-check-circle text-success me-1"></i>With Arrears <span class="badge bg-success ms-1" id="soa-with-badge">0</span>
                                                    </button>
                                                </li>
                                                <li class="nav-item">
                                                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#soa-without-list" type="button">
                                                        <i class="bi bi-exclamation-triangle text-warning me-1"></i>Missing <span class="badge bg-warning ms-1" id="soa-without-badge">0</span>
                                                    </button>
                                                </li>
                                                <li class="nav-item">
                                                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#soa-ineligible-list" type="button">
                                                        <i class="bi bi-dash-circle text-secondary me-1"></i>Ineligible <span class="badge bg-secondary ms-1" id="soa-ineligible-badge">0</span>
                                                    </button>
                                                </li>
                                            </ul>
                                            <div class="tab-content">
                                                <div class="tab-pane fade show active" id="soa-with-list">
                                                    <div class="table-responsive"><table class="table table-hover table-sm" id="soa-with-table">
                                                        <thead><tr><th scope="col">Block/Lot</th><th scope="col">Owner</th><th scope="col">Lot Area</th><th scope="col">Amount</th><th scope="col">Status</th><th scope="col">Email</th></tr></thead>
                                                        <tbody></tbody>
                                                    </table></div>
                                                </div>
                                                <div class="tab-pane fade" id="soa-without-list">
                                                    <div class="mb-2 d-flex justify-content-between align-items-center">
                                                        <div class="form-check">
                                                            <input class="form-check-input" type="checkbox" id="select-all-missing">
                                                            <label class="form-check-label" for="select-all-missing"><strong>Select All</strong></label>
                                                        </div>
                                                        <button class="btn btn-warning btn-sm" id="generate-selected-arrears-btn" disabled>
                                                            <i class="bi bi-lightning-charge me-1"></i>Generate Arrears for Selected
                                                        </button>
                                                    </div>
                                                    <div class="table-responsive"><table class="table table-hover table-sm" id="soa-without-table">
                                                        <thead><tr><th scope="col" width="40"><input type="checkbox" class="form-check-input" id="select-all-missing-top"></th><th scope="col">Block/Lot</th><th scope="col">Owner</th><th scope="col">Lot Area</th><th scope="col">BAD</th><th scope="col">Email</th></tr></thead>
                                                        <tbody></tbody>
                                                    </table></div>
                                                </div>
                                                <div class="tab-pane fade" id="soa-ineligible-list">
                                                    <div class="table-responsive"><table class="table table-hover table-sm" id="soa-ineligible-table">
                                                        <thead><tr><th scope="col">Block/Lot</th><th scope="col">Owner</th><th scope="col">Lot Area</th><th scope="col">BAD</th><th scope="col">Reason</th></tr></thead>
                                                        <tbody></tbody>
                                                    </table></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-envelope-paper me-1"></i> Bulk Send SOA by Month</strong></div>
                                    <div class="card-body">
                                        <p class="text-muted small">Send SOA emails to all homeowners with unpaid arrears for the selected month.</p>
                                        <div class="row g-2 align-items-end">
                                            <div class="col-6">
                                                <label for="bulk-soa-month" class="form-label">Month</label>
                                                <select id="bulk-soa-month" class="form-select">${monthOptions}</select>
                                            </div>
                                            <div class="col-6">
                                                <label for="bulk-soa-year" class="form-label">Year</label>
                                                <input type="number" id="bulk-soa-year" class="form-control" value="${currentYear}">
                                            </div>
                                            <div class="col-12 mt-2">
                                                <button id="bulk-send-soa-month-btn" class="btn btn-info w-100"><i class="bi bi-envelope-paper me-1"></i>Send SOAs for Month</button>
                                            </div>
                                        </div>
                                        <div id="bulk-soa-month-result" class="alert mt-2" style="display:none;"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Import -->
                            <div class="tab-pane fade" id="admin-import">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-cloud-upload me-1"></i> Unified Import (CSV or XLSX)</strong></div>
                                    <div class="card-body">
                                        <div class="row gy-4">
                                            <div class="col-lg-6">
                                                <p class="text-muted small">Bulk import data across modules.</p>
                                                <form class="import-form" id="unified-import-form">
                                                    <div class="mb-3">
                                                        <label class="form-label">Import Type</label>
                                                        <select class="form-select" name="import_type" id="import-type-select" required>
                                                            <option value="">Choose...</option>
                                                            <option value="owners">Owners</option>
                                                            <option value="properties">Properties</option>
                                                            <option value="payments">Payments</option>
                                                            <option value="expenses">Expenses</option>
                                                            <option value="car_stickers">Car Stickers</option>
                                                        </select>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label">File (CSV / XLSX)</label>
                                                        <input type="file" class="form-control" name="import_file" id="import-file-input" required accept=".csv,.xlsx">
                                                        <div class="form-text" id="import-headers-hint">Pick a type to see the required headers.</div>
                                                    </div>
                                                    <div class="d-flex gap-2 flex-wrap">
                                                        <button type="button" class="btn btn-outline-secondary" id="download-template-btn"><i class="bi bi-download me-1"></i>Download Template</button>
                                                        <button type="submit" class="btn btn-secondary"><i class="bi bi-upload me-1"></i>Upload</button>
                                                    </div>
                                                </form>
                                            </div>
                                            <div class="col-lg-6">
                                                <h6>Required &amp; Optional Headers</h6>
                                                <ul class="small mb-3">
                                                    <li><strong>Owners</strong>: first_name, last_name <span class="text-muted">(+ email, phone)</span></li>
                                                    <li><strong>Properties</strong>: block, lot <span class="text-muted">(+ lot_area, model, etc.)</span></li>
                                                    <li><strong>Payments</strong>: block, lot, payment_type, amount <span class="text-muted">(+ or_number, payment_date)</span></li>
                                                    <li><strong>Expenses</strong>: expense_date, category, amount <span class="text-muted">(+ description, vendor)</span></li>
                                                    <li><strong>Car Stickers</strong>: block, lot, sticker_number <span class="text-muted">(+ plate_number, etc.)</span></li>
                                                </ul>
                                                <div class="alert alert-info small mb-0">
                                                    <i class="bi bi-lightbulb me-1"></i><strong>Tip:</strong> Download the template for each type to get started.
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- System Overview -->
                            <div class="tab-pane fade" id="admin-tools">
                                <div class="card">
                                    <div class="card-header"><strong><i class="bi bi-database-gear me-1"></i> System Overview</strong></div>
                                    <div class="card-body">
                                        <button id="load-system-overview-btn" class="btn btn-outline-primary mb-3"><i class="bi bi-arrow-clockwise me-1"></i>Load System Overview</button>
                                        <div id="system-overview-content" style="display:none;">
                                            <div class="row g-3" id="system-overview-cards"></div>
                                            <h6 class="mt-4"><i class="bi bi-clock-history me-1"></i>Recent Activity</h6>
                                            <div class="table-responsive">
                                                <table class="table table-sm table-hover" id="recent-activity-table">
                                                    <thead><tr><th scope="col">Time</th><th scope="col">User</th><th scope="col">Action</th><th scope="col">Details</th></tr></thead>
                                                    <tbody></tbody>
                                                </table>
                                            </div>
                                            <h6 class="mt-4"><i class="bi bi-hdd-stack me-1"></i>Database Tables</h6>
                                            <div class="table-responsive">
                                                <table class="table table-sm table-hover" id="db-tables-table">
                                                    <thead><tr><th scope="col">Table</th><th scope="col" class="text-end">Rows</th><th scope="col" class="text-end">Size (MB)</th></tr></thead>
                                                    <tbody></tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Data Health -->
                            <div class="tab-pane fade" id="admin-health">
                                <div class="card mb-3">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <strong><i class="bi bi-heart-pulse me-1"></i> Data Integrity Report</strong>
                                        <button id="run-health-check-btn" class="btn btn-sm btn-primary"><i class="bi bi-arrow-clockwise me-1"></i>Run Health Check</button>
                                    </div>
                                    <div class="card-body">
                                        <p class="text-muted small">Scan the database for data quality issues. Click on any issue count to see affected records.</p>
                                        <div id="health-check-results" style="display:none;">
                                            <div class="row g-2 mb-3" id="health-summary-cards"></div>
                                            <div class="row g-2" id="health-issue-cards"></div>
                                        </div>
                                        <div id="health-check-loading" style="display:none;" class="text-center p-4">
                                            <div class="spinner-border"></div><p class="mt-2 text-muted">Scanning database...</p>
                                        </div>
                                    </div>
                                </div>
                                <div class="card" id="health-detail-card" style="display:none;">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <strong id="health-detail-title">Issue Details</strong>
                                        <button class="btn btn-sm btn-outline-secondary" id="close-health-detail" aria-label="Close" title="Close"><i class="bi bi-x-lg"></i></button>
                                    </div>
                                    <div class="card-body">
                                        <div class="table-responsive" id="health-detail-table-container"></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Sessions & Activity -->
                            <div class="tab-pane fade" id="admin-sessions">
                                <div class="card mb-3">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <strong><i class="bi bi-people me-1"></i> Users &amp; Sessions</strong>
                                        <button id="admin-sessions-refresh-btn" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</button>
                                    </div>
                                    <div class="card-body">
                                        <p class="text-muted small">Presence is derived from recent activity. Use <strong>Force logout</strong> to end a user's session on their next request.</p>
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover align-middle">
                                                <thead><tr><th scope="col">User</th><th scope="col">Status</th><th scope="col">Last Active</th><th scope="col">Last Login</th><th scope="col" class="text-center">Logins</th><th scope="col" class="text-end">Action</th></tr></thead>
                                                <tbody id="admin-sessions-body"></tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                                <div class="card">
                                    <div class="card-header d-flex justify-content-between align-items-center gap-2 flex-wrap">
                                        <strong><i class="bi bi-clock-history me-1"></i> Recent Admin Activity</strong>
                                        <div class="d-flex gap-2">
                                            <input type="text" id="admin-activity-filter" class="form-control form-control-sm" placeholder="Filter (e.g. LOGIN, SETTINGS)…" style="max-width:220px;">
                                            <button id="admin-activity-refresh-btn" aria-label="Search" title="Search" class="btn btn-sm btn-outline-secondary"><i class="bi bi-search"></i></button>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <div class="table-responsive">
                                            <table class="table table-sm table-hover">
                                                <thead><tr><th scope="col">Time</th><th scope="col">User</th><th scope="col">Action</th><th scope="col">Details</th></tr></thead>
                                                <tbody id="admin-activity-body"></tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    ` : ''}
                </div>`;

                // ===== POST-RENDER WIRING =====

                // Bond Types + Admin Tools (superadmin only)
                if (isSuperadmin) {
                    // SOA Coverage Report wiring
                    // @ts-ignore
                    this.wireSOACoverageReport(container, monthOptions);

                    // System Overview wiring
                    container.querySelector('#load-system-overview-btn')?.addEventListener('click', () => this.loadSystemOverview());

                    // Data Health wiring
                    container.querySelector('#run-health-check-btn')?.addEventListener('click', () => this.runDataHealthCheck());
                    container.querySelector('#close-health-detail')?.addEventListener('click', () => {
                        document.getElementById('health-detail-card').style.display = 'none';
                    });

                    // Integrations tab — lazy load on first show, refresh on demand
                    this._integrationsLoaded = false;
                    container.querySelector('#integrations-tab')?.addEventListener('shown.bs.tab', () => {
                        if (!this._integrationsLoaded) this.loadIntegrations();
                    });
                    container.querySelector('#integrations-refresh-btn')?.addEventListener('click', () => this.loadIntegrations());

                    // Sessions & Activity pill (inside Admin Tools) — lazy load on show
                    this._adminSessionsLoaded = false;
                    container.querySelector('#admin-sessions-pill')?.addEventListener('shown.bs.tab', () => {
                        if (!this._adminSessionsLoaded) { this.loadAdminSessions(); this.loadAdminActivity(); }
                    });
                    container.querySelector('#admin-sessions-refresh-btn')?.addEventListener('click', () => this.loadAdminSessions());
                    container.querySelector('#admin-activity-refresh-btn')?.addEventListener('click', () => this.loadAdminActivity());
                    container.querySelector('#admin-activity-filter')?.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter') this.loadAdminActivity();
                    });
                }

                // Invoice history preference (Billing tab) — same API as Invoices page
                if (typeof this._wireInvoiceHistoryPreference === 'function'
                    && container.querySelector('#invoice-history-pref-card')) {
                    this._wireInvoiceHistoryPreference(container);
                }

                // Import helper wiring (header hints + template download)
                const importTypeSelect = container.querySelector('#import-type-select');
                const headersHint = container.querySelector('#import-headers-hint');
                const downloadTemplateBtn = container.querySelector('#download-template-btn');
                const headerTemplates = {
                    owners: 'first_name, last_name, email, phone',
                    properties: 'block, lot, lot_area, model, owner_first_name, owner_last_name, buyers_acceptance_date, move_in_date, status, is_pasalo',
                    payments: 'block, lot, payment_type, amount, or_number, payment_date',
                    expenses: 'expense_date, category, amount, description, vendor, receipt_number',
                    car_stickers: 'block, lot, sticker_number, plate_number, vehicle_make_model, year_issued'
                };

                const updateHeadersHint = () => {
                    const type = importTypeSelect?.value;
                    if (headersHint) headersHint.textContent = type ? `Headers: ${headerTemplates[type] || 'See template for details.'}` : 'Pick a type to see the required headers.';
                };

                if (importTypeSelect) {
                    importTypeSelect.addEventListener('change', updateHeadersHint);
                    updateHeadersHint();
                }
                if (downloadTemplateBtn) {
                    downloadTemplateBtn.addEventListener('click', () => this.handleDownloadImportTemplate(importTypeSelect?.value));
                }

                // Logo file preview
                const logoInput = container.querySelector('#logo-file-input');
                if (logoInput) {
                    logoInput.addEventListener('change', (e) => {
                        const file = e.target.files[0];
                        const previewContainer = container.querySelector('#logo-file-preview-container');
                        if (file && previewContainer) {
                            const reader = new FileReader();
                            reader.onload = (ev) => {
                                previewContainer.innerHTML = `<img src="${ev.target.result}" alt="Logo Preview" style="max-height:80px;border:1px solid #dee2e6;border-radius:6px;padding:4px;background:#fff;">
                                <span class="text-success small ms-2"><i class="bi bi-check-circle"></i> New logo selected</span>`;
                            };
                            reader.readAsDataURL(file);
                        }
                    });
                }

                // Logo URL live preview
                const logoUrlInput = container.querySelector('#logo-url-input');
                if (logoUrlInput) {
                    const updateUrlPreview = () => {
                        const url = logoUrlInput.value.trim();
                        const previewContainer = container.querySelector('#logo-url-preview-container');
                        if (!previewContainer) return;
                        if (url) {
                            previewContainer.innerHTML = `<img src="${url}" alt="Logo Preview" style="max-height:80px;border:1px solid #dee2e6;border-radius:6px;padding:4px;background:#fff;" onerror="this.parentElement.innerHTML='<span class=\\'text-danger small\\'><i class=\\'bi bi-x-circle\\'></i> Failed to load image</span>'">`;
                        } else {
                            previewContainer.innerHTML = '<span class="text-muted small">No logo URL set</span>';
                        }
                    };
                    logoUrlInput.addEventListener('input', updateUrlPreview);
                    logoUrlInput.addEventListener('paste', () => setTimeout(updateUrlPreview, 100));
                }

                // Set current month on all month selectors
                container.querySelectorAll('#bulk-soa-month, #soa-report-month').forEach(sel => {
                    if (sel) sel.value = currentMonth;
                });

                // Show, in plain words, which month's dues each choice means right now.
                container.querySelectorAll('input[name="billing_period_offset"]').forEach(radio => {
                    radio.addEventListener('change', () => {
                        const out = document.getElementById('billing-rule-example');
                        // @ts-ignore
                        if (out) out.innerHTML = this._billingRuleExample(radio.value);
                    });
                });

                // ===== BILLING DUES & FEES SAVE =====
                container.querySelector('#save-billing-general-btn')?.addEventListener('click', async (e) => {
                    const btn = e.currentTarget;
                    const status = document.getElementById('billing-general-save-status');
                    // @ts-ignore
                    const esoaMode = document.querySelector('input[name="esoa_generation_mode"]:checked')?.value || 'automatic';
                    // @ts-ignore
                    const billingRule = document.querySelector('input[name="billing_period_offset"]:checked')?.value || this._billingRuleValue();
                    const payload = {
                        // @ts-ignore
                        prorate_first_month: document.getElementById('billing-prorate')?.checked ? '1' : '0',
                        mod_billing_period_offset: billingRule,
                        esoa_generation_mode: esoaMode,
                        // @ts-ignore
                        payment_terms_good_standing: document.getElementById('billing-payment-terms-gs')?.checked ? '1' : '0',
                    };
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                    const result = await this.api('save_settings', payload, 'POST');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Dues & Fees';
                    if (result && result.status === 'success') {
                        Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                        if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                    } else {
                        if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                    }
                });

                // ===== SMTP SETTINGS SAVE =====
                container.querySelector('#save-smtp-settings-btn')?.addEventListener('click', async (e) => {
                    const btn = e.currentTarget;
                    const status = document.getElementById('smtp-save-status');
                    const payload = {
                        // @ts-ignore
                        smtp_host: document.getElementById('smtp-host')?.value || '',
                        // @ts-ignore
                        smtp_port: document.getElementById('smtp-port')?.value || '',
                        // @ts-ignore
                        smtp_secure: document.getElementById('smtp-secure')?.value || 'tls',
                        // @ts-ignore
                        smtp_user: document.getElementById('smtp-user')?.value || '',
                        // @ts-ignore
                        smtp_pass: document.getElementById('smtp-pass')?.value || '',
                    };
                    if (!payload.smtp_pass) {
                        delete payload.smtp_pass;
                    }
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                    const result = await this.api('save_settings', payload, 'POST');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Email Settings';
                    if (result && result.status === 'success') {
                        Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                        if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                    } else {
                        if (status) { status.textContent = '\u2716 Failed'; status.className = 'text-danger small'; }
                    }
                });

                // ===== MODULE SETTINGS TAB WIRING =====
                this.renderModuleSettingsTab();
                container.querySelector('#save-all-module-settings-btn')?.addEventListener('click', () => this.saveAllModuleSettings());

                // ===== SOA TEMPLATES TAB WIRING =====
                document.getElementById('soatpl-tab')?.addEventListener('shown.bs.tab', () => {
                    if (!this._soaTplLoaded) this.loadSoaTemplates();
                });

                // SOA header identity (subdivision name + address) — writes the
                // same global settings used across the app (single source of truth).
                const wireSoaHdrCount = (inputId, countId, max) => {
                    const inp = document.getElementById(inputId);
                    const cnt = document.getElementById(countId);
                    if (!inp || !cnt) return;
                    const upd = () => {
                        // @ts-ignore
                        const len = inp.value.length;
                        cnt.textContent = `${len}/${max}`;
                        cnt.classList.toggle('text-danger', len >= max);
                    };
                    inp.addEventListener('input', upd);
                    upd();
                };
                wireSoaHdrCount('soa-hdr-name', 'soa-hdr-name-count', 60);
                wireSoaHdrCount('soa-hdr-address', 'soa-hdr-address-count', 90);

                container.querySelector('#save-soa-header-btn')?.addEventListener('click', async (e) => {
                    const btn = e.currentTarget;
                    const status = document.getElementById('soa-header-save-status');
                    const nameEl = document.getElementById('soa-hdr-name');
                    const addrEl = document.getElementById('soa-hdr-address');
                    const payload = {
                        // @ts-ignore
                        company_name: (nameEl?.value || '').trim(),
                        // @ts-ignore
                        hoa_address: (addrEl?.value || '').trim(),
                    };
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                    try {
                        const result = await this.api('save_settings', payload, 'POST');
                        if (result && result.status === 'success') {
                            Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                            if (status) { status.textContent = '✔ Saved'; status.className = 'text-success small'; setTimeout(() => status.textContent = '', 3000); }
                            this.showToast('SOA header updated.', 'success');
                        } else if (status) {
                            status.textContent = '✖ Failed'; status.className = 'text-danger small';
                        }
                    } catch (err) {
                        if (status) { status.textContent = '✖ ' + err.message; status.className = 'text-danger small'; }
                    } finally {
                        btn.disabled = false;
                        btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save SOA Header';
                    }
                });

                // ===== REFERENCE DATA TAB WIRING =====
                document.getElementById('refdata-tab')?.addEventListener('shown.bs.tab', () => {
                    if (!this._refDataLoaded) this.loadReferenceData();
                });
                container.querySelector('#refdata-search')?.addEventListener('input', (e) => this.filterReferenceData(e.target.value));
                container.querySelector('#add-refdata-category-btn')?.addEventListener('click', () => this.showAddCategoryModal());

                // ===== DEEP-LINK TAB ACTIVATION (e.g. #/settings/billing) =====
                if (tabId) {
                    // Backward-compatible tab ID mapping
                    const tabMap = { general: 'profile', legal: 'email', 'soa-mgmt': 'admin', import: 'admin', tools: 'admin', health: 'admin', 'soa-templates': 'soatpl' };
                    const resolvedTab = tabMap[tabId] || tabId;
                    setTimeout(() => {
                        const tabEl = document.getElementById(`${resolvedTab}-tab`);
                        if (tabEl && typeof bootstrap !== 'undefined') {
                            new bootstrap.Tab(tabEl).show();
                        }
                    }, 50);
                }
            };

App.handleSaveSettings = async function (e) {
                e.preventDefault();
                const isCutoffForm = e.target.id === 'soa-cutoff-form';
                const result = await this.api('save_settings', new FormData(e.target), 'POST');
                if (result) {
                    if (isCutoffForm) {
                        const statusEl = document.getElementById('event-apply-result');
                        if (statusEl) {
                            statusEl.className = 'alert alert-success small mt-3 mb-0';
                            statusEl.innerHTML = '<i class="bi bi-check-circle me-1"></i>Settings saved and MySQL event updated successfully.';
                            statusEl.style.display = '';
                            setTimeout(() => { statusEl.style.display = 'none'; }, 5000);
                        }
                        // Refresh settings cache silently, then re-run generation
                        // in case we are past the cutoff day+time right now and
                        // generation hadn't fired yet with the old/missing settings.
                        const s = await this.api('get_settings', {}, 'GET').catch(() => null);
                        if (s) this.settings = s.settings;
                        this.checkAndGenerateMonthlyArrears();
                    } else {
                        App.notify.success(result.message);
                        this.settings = {};
                        await this.router();
                    }
                }
            };

App.wireSOACoverageReport = function (container) {
                const runBtn = container.querySelector('#run-soa-coverage-btn');
                const exportBtn = container.querySelector('#export-soa-coverage-btn');

                if (runBtn) {
                    runBtn.addEventListener('click', () => this.loadSOACoverageReport());
                }
                if (exportBtn) {
                    exportBtn.addEventListener('click', () => this.exportSOACoverageCSV());
                }

                // Select-all checkboxes for missing arrears
                const selectAllMissing = container.querySelector('#select-all-missing');
                const selectAllTop = container.querySelector('#select-all-missing-top');
                const genSelectedBtn = container.querySelector('#generate-selected-arrears-btn');

                const syncCheckboxes = (checked) => {
                    container.querySelectorAll('.soa-missing-check').forEach(cb => cb.checked = checked);
                    if (selectAllMissing) selectAllMissing.checked = checked;
                    if (selectAllTop) selectAllTop.checked = checked;
                    if (genSelectedBtn) genSelectedBtn.disabled = !checked;
                };

                if (selectAllMissing) selectAllMissing.addEventListener('change', (e) => syncCheckboxes(e.target.checked));
                if (selectAllTop) selectAllTop.addEventListener('change', (e) => syncCheckboxes(e.target.checked));

                // Generate selected arrears
                if (genSelectedBtn) {
                    genSelectedBtn.addEventListener('click', () => this.generateSelectedArrears());
                }

                // Delegate checkbox change to update button state
                container.addEventListener('change', async (e) => {
                    if (e.target.classList.contains('soa-missing-check')) {
                        const anyChecked = container.querySelectorAll('.soa-missing-check:checked').length > 0;
                        if (genSelectedBtn) genSelectedBtn.disabled = !anyChecked;
                    }
                });
            };

App.loadSOACoverageReport = async function () {
                // @ts-ignore
                const month = document.getElementById('soa-report-month')?.value;
                // @ts-ignore
                const year = document.getElementById('soa-report-year')?.value;
                if (!month || !year) return;

                const btn = document.getElementById('run-soa-coverage-btn');
                // @ts-ignore
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading...'; }

                try {
                    const result = await this.api(`get_soa_coverage_report&month=${month}&year=${year}`, {}, 'GET');
                    if (!result || result.status !== 'success') {
                        this.showNotification('Failed to load SOA coverage report.', 'danger');
                        return;
                    }

                    const { data } = result;
                    this._soaCoverageData = data;

                    // Update summary cards
                    document.getElementById('soa-coverage-summary').style.display = '';
                    document.getElementById('soa-total-props').textContent = data.summary.total_properties;
                    document.getElementById('soa-with-arrear').textContent = data.summary.with_arrear;
                    document.getElementById('soa-without-arrear').textContent = data.summary.without_arrear;
                    document.getElementById('soa-ineligible').textContent = data.summary.ineligible;

                    // Update badges
                    document.getElementById('soa-with-badge').textContent = data.summary.with_arrear;
                    document.getElementById('soa-without-badge').textContent = data.summary.without_arrear;
                    document.getElementById('soa-ineligible-badge').textContent = data.summary.ineligible;

                    // Populate WITH arrears table
                    const withTbody = document.querySelector('#soa-with-table tbody');
                    withTbody.innerHTML = data.with_arrear.map(p => `
                        <tr>
                            <td>${this.formatBlockLot(p.block, p.lot)}</td>
                            <td>${this.sanitizeHTML(p.owner_name || '-')}</td>
                            <td>${p.lot_area} sqm</td>
                            <td>${this.formatCurrency(p.arrear_amount)}</td>
                            <td><span class="badge ${p.arrear_status === 'paid' ? 'bg-success' : 'bg-danger'}">${p.arrear_status}</span></td>
                            <td>${p.email ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-danger"></i>'}</td>
                        </tr>
                    `).join('') || '<tr><td colspan="6" class="text-center text-muted">None</td></tr>';

                    // Populate WITHOUT arrears (missing) table
                    const withoutTbody = document.querySelector('#soa-without-table tbody');
                    withoutTbody.innerHTML = data.without_arrear.map(p => `
                        <tr>
                            <td><input type="checkbox" class="form-check-input soa-missing-check" value="${p.id}"></td>
                            <td>${this.formatBlockLot(p.block, p.lot)}</td>
                            <td>${this.sanitizeHTML(p.owner_name || '-')}</td>
                            <td>${p.lot_area} sqm</td>
                            <td>${p.buyers_acceptance_date || '-'}</td>
                            <td>${p.email ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-danger"></i>'}</td>
                        </tr>
                    `).join('') || '<tr><td colspan="6" class="text-center text-muted">All eligible properties have arrears for this period.</td></tr>';

                    // Populate INELIGIBLE table
                    const ineligibleTbody = document.querySelector('#soa-ineligible-table tbody');
                    ineligibleTbody.innerHTML = data.ineligible.map(p => `
                        <tr>
                            <td>${this.formatBlockLot(p.block, p.lot)}</td>
                            <td>${this.sanitizeHTML(p.owner_name || '-')}</td>
                            <td>${p.lot_area} sqm</td>
                            <td>${p.buyers_acceptance_date || '-'}</td>
                            <td><span class="badge bg-secondary">${p.reason}</span></td>
                        </tr>
                    `).join('') || '<tr><td colspan="5" class="text-center text-muted">None</td></tr>';

                    document.getElementById('soa-coverage-results').style.display = '';
                    // @ts-ignore
                    document.getElementById('export-soa-coverage-btn').disabled = false;

                    // Reset select-all checkboxes
                    const sa1 = document.getElementById('select-all-missing');
                    const sa2 = document.getElementById('select-all-missing-top');
                    // @ts-ignore
                    if (sa1) sa1.checked = false;
                    // @ts-ignore
                    if (sa2) sa2.checked = false;
                    const genBtn = document.getElementById('generate-selected-arrears-btn');
                    // @ts-ignore
                    if (genBtn) genBtn.disabled = true;

                } catch (err) {
                    console.error('SOA coverage error:', err);
                    this.showNotification('Error loading SOA coverage report.', 'danger');
                } finally {
                    // @ts-ignore
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-search me-1"></i>Run Report'; }
                }
            };

App.generateSelectedArrears = async function () {
                const checkboxes = document.querySelectorAll('.soa-missing-check:checked');
                // @ts-ignore
                const propertyIds = Array.from(checkboxes).map(cb => parseInt(cb.value));
                // @ts-ignore
                const month = document.getElementById('soa-report-month')?.value;
                // @ts-ignore
                const year = document.getElementById('soa-report-year')?.value;

                if (propertyIds.length === 0) {
                    this.showNotification('No properties selected.', 'warning');
                    return;
                }

                if (!await App.notify.confirm(`Generate arrears for ${propertyIds.length} selected properties for ${new Date(0, month - 1).toLocaleString('en-US', {month: 'long'})} ${year}?`)) return;

                const btn = document.getElementById('generate-selected-arrears-btn');
                // @ts-ignore
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating...'; }

                try {
                    const result = await this.api('generate_arrears_for_properties', {
                        property_ids: propertyIds,
                        month: parseInt(month),
                        year: parseInt(year)
                    }, 'POST');

                    if (result) {
                        this.showNotification(result.message, 'success');
                        // Reload the report
                        await this.loadSOACoverageReport();
                    }
                } catch (err) {
                    this.showNotification('Error generating arrears.', 'danger');
                } finally {
                    // @ts-ignore
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-lightning-charge me-1"></i>Generate Arrears for Selected'; }
                }
            };

App.exportSOACoverageCSV = function () {
                if (!this._soaCoverageData) return;
                const d = this._soaCoverageData;
                const monthName = new Date(0, d.month - 1).toLocaleString('en-US', {month: 'long'});

                let csv = `SOA Coverage Report - ${monthName} ${d.year}\n\n`;
                csv += 'Category,Block,Lot,Owner,Lot Area,Status,Email\n';

                d.with_arrear.forEach(p => {
                    csv += `"With Arrear","${p.block}","${p.lot}","${(p.owner_name || '').replace(/"/g, '""')}",${p.lot_area},"${p.arrear_status}","${p.email || ''}"\n`;
                });
                d.without_arrear.forEach(p => {
                    csv += `"Missing","${p.block}","${p.lot}","${(p.owner_name || '').replace(/"/g, '""')}",${p.lot_area},"N/A","${p.email || ''}"\n`;
                });
                d.ineligible.forEach(p => {
                    csv += `"Ineligible","${p.block}","${p.lot}","${(p.owner_name || '').replace(/"/g, '""')}",${p.lot_area},"${p.reason}","${p.email || ''}"\n`;
                });

                const blob = new Blob([csv], { type: 'text/csv' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `soa_coverage_${d.year}_${d.month}.csv`;
                a.click();
                URL.revokeObjectURL(url);
            };

App.loadSystemOverview = async function () {
                const btn = document.getElementById('load-system-overview-btn');
                // @ts-ignore
                if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Loading...'; }

                try {
                    const result = await this.api('get_system_overview', {}, 'GET');
                    if (!result || result.status !== 'success') {
                        this.showNotification('Failed to load system overview.', 'danger');
                        return;
                    }

                    const { data } = result;
                    document.getElementById('system-overview-content').style.display = '';

                    // Overview cards
                    const cardsHtml = `
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-primary">${data.users_by_role.reduce((s,u) => s + parseInt(u.count), 0)}</div>
                                <small class="text-muted">Total Users</small>
                                <div class="small text-muted">${data.users_by_role.map(u => `${u.role}: ${u.count}`).join(', ')}</div>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-success">${data.tables.reduce((s,t) => s + parseInt(t.table_rows || 0), 0).toLocaleString()}</div>
                                <small class="text-muted">Total Records</small>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-info">${data.tables.length}</div>
                                <small class="text-muted">Database Tables</small>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-warning">${data.tables.reduce((s,t) => s + parseFloat(t.data_mb || 0), 0).toFixed(2)} MB</div>
                                <small class="text-muted">Database Size</small>
                            </div></div>
                        </div>
                    `;
                    document.getElementById('system-overview-cards').innerHTML = cardsHtml;

                    // Recent activity
                    const actTbody = document.querySelector('#recent-activity-table tbody');
                    actTbody.innerHTML = data.recent_activity.map(a => `
                        <tr>
                            <td><small>${new Date(a.created_at).toLocaleString()}</small></td>
                            <td>${this.sanitizeHTML(a.user_name)}</td>
                            <td><span class="badge bg-info">${a.action}</span></td>
                            <td><small>${this.sanitizeHTML((a.details || '').substring(0, 120))}</small></td>
                        </tr>
                    `).join('') || '<tr><td colspan="4" class="text-center text-muted">No recent activity.</td></tr>';

                    // Database tables
                    const dbTbody = document.querySelector('#db-tables-table tbody');
                    dbTbody.innerHTML = data.tables.map(t => `
                        <tr>
                            <td><code>${t.table_name}</code></td>
                            <td class="text-end">${parseInt(t.table_rows || 0).toLocaleString()}</td>
                            <td class="text-end">${t.data_mb}</td>
                        </tr>
                    `).join('');

                } catch (err) {
                    console.error('System overview error:', err);
                    this.showNotification('Error loading system overview.', 'danger');
                } finally {
                    // @ts-ignore
                    if (btn) { btn.disabled = false; btn.innerHTML = '<i class="bi bi-arrow-clockwise me-1"></i>Load System Overview'; }
                }
            };

App.showAlert = function (elOrMsg, type, html) {
                // Dual signature:
                //   showAlert(el, type, html)  — settings health/overview panels
                //   showAlert(message, type)   — legacy 2-arg callers (guards, modules)
                if (typeof elOrMsg === 'string' && html === undefined) {
                    if (typeof this.showNotification === 'function') {
                        return this.showNotification(elOrMsg, type || 'info');
                    }
                    return;
                }
                const el = elOrMsg;
                if (!el) return;
                el.className = `alert alert-${type} mt-3`;
                el.innerHTML = html;
                el.style.display = 'block';
};

App.runDataHealthCheck = async function () {
                const loading = document.getElementById('health-check-loading');
                const results = document.getElementById('health-check-results');
                if (loading) loading.style.display = '';
                if (results) results.style.display = 'none';

                try {
                    const result = await this.api('get_data_health_report', {}, 'GET');
                    if (!result || result.status !== 'success') {
                        this.showNotification('Failed to run data health check.', 'danger');
                        return;
                    }

                    this._healthData = result.data;
                    const d = result.data;

                    // Summary cards (totals)
                    const summaryHtml = `
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-primary">${d.total_active_properties}</div>
                                <small>Active Properties</small>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-info">${d.total_owners}</div>
                                <small>Total Owners</small>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-success">${d.total_payments.toLocaleString()}</div>
                                <small>Payment Records</small>
                            </div></div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="card text-center"><div class="card-body py-2">
                                <div class="fs-4 fw-bold text-warning">${d.total_arrears.toLocaleString()}</div>
                                <small>Arrear Records</small>
                            </div></div>
                        </div>
                    `;
                    document.getElementById('health-summary-cards').innerHTML = summaryHtml;

                    // Issue cards
                    const issues = [
                        { key: 'properties_no_owner', label: 'Properties Without Owner', icon: 'person-x', color: 'danger' },
                        { key: 'properties_no_lot_area', label: 'Properties No Lot Area', icon: 'rulers', color: 'warning' },
                        { key: 'properties_no_bad', label: 'No Acceptance Date', icon: 'calendar-x', color: 'warning' },
                        { key: 'owners_no_email', label: 'Owners Without Email', icon: 'envelope-x', color: 'danger' },
                        { key: 'owners_no_phone', label: 'Owners Without Phone', icon: 'phone-x', color: 'info' },
                        { key: 'payments_no_or', label: 'Payments No OR#', icon: 'receipt', color: 'warning' },
                        { key: 'duplicate_or_numbers', label: 'Duplicate OR Numbers', icon: 'files', color: 'danger' },
                        { key: 'orphan_payments', label: 'Orphan Payments', icon: 'link-45deg', color: 'danger' },
                        { key: 'movein_no_bad', label: 'Move-in but No BAD', icon: 'house-exclamation', color: 'info' },
                    ];

                    const issueHtml = issues.map(issue => {
                        const count = d[issue.key] || 0;
                        const bgClass = count > 0 ? `text-${issue.color}` : 'text-success';
                        const statusIcon = count > 0 ? 'exclamation-triangle' : 'check-circle';
                        return `
                            <div class="col-6 col-md-4 col-lg-3">
                                <div class="card h-100 health-issue-card ${count > 0 ? 'cursor-pointer' : ''}" ${count > 0 ? `data-issue="${issue.key}"` : ''} style="${count > 0 ? 'cursor:pointer;' : ''}">
                                    <div class="card-body text-center py-3">
                                        <i class="bi bi-${issue.icon} fs-3 ${bgClass}"></i>
                                        <div class="fs-3 fw-bold ${bgClass}">${count}</div>
                                        <small class="text-muted">${issue.label}</small>
                                        <div><i class="bi bi-${statusIcon} ${bgClass} small"></i></div>
                                    </div>
                                </div>
                            </div>
                        `;
                    }).join('');
                    document.getElementById('health-issue-cards').innerHTML = issueHtml;

                    // Wire click handlers for drill-down
                    document.querySelectorAll('.health-issue-card[data-issue]').forEach(card => {
                        // @ts-ignore
                        card.addEventListener('click', () => this.loadHealthDetail(card.dataset.issue));
                    });

                    if (results) results.style.display = '';
                } catch (err) {
                    console.error('Health check error:', err);
                    this.showNotification('Error running data health check.', 'danger');
                } finally {
                    if (loading) loading.style.display = 'none';
                }
            };

App.loadHealthDetail = async function (issueType) {
                const card = document.getElementById('health-detail-card');
                const titleEl = document.getElementById('health-detail-title');
                const tableContainer = document.getElementById('health-detail-table-container');
                if (!card || !tableContainer) return;

                card.style.display = '';
                tableContainer.innerHTML = '<div class="text-center p-3"><div class="spinner-border spinner-border-sm"></div></div>';

                const labels = {
                    properties_no_owner: 'Properties Without Owner',
                    properties_no_lot_area: 'Properties Without Lot Area',
                    properties_no_bad: 'Properties Without Acceptance Date',
                    owners_no_email: 'Owners Without Email',
                    owners_no_phone: 'Owners Without Phone',
                    duplicate_or_numbers: 'Duplicate OR Numbers',
                    movein_no_bad: 'Properties with Move-in but No Acceptance Date'
                };
                if (titleEl) titleEl.textContent = labels[issueType] || issueType;

                try {
                    const result = await this.api(`get_data_health_details&type=${issueType}`, {}, 'GET');
                    if (!result || !result.data) {
                        tableContainer.innerHTML = '<p class="text-muted">No data available.</p>';
                        return;
                    }

                    const records = result.data;
                    if (records.length === 0) {
                        tableContainer.innerHTML = '<p class="text-success"><i class="bi bi-check-circle me-1"></i>No issues found.</p>';
                        return;
                    }

                    // Build table dynamically based on columns
                    const columns = Object.keys(records[0]);
                    let html = '<table class="table table-sm table-hover"><thead><tr>';
                    columns.forEach(col => { html += `<th scope="col">${col.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase())}</th>`; });
                    html += '</tr></thead><tbody>';
                    records.forEach(rec => {
                        html += '<tr>';
                        columns.forEach(col => {
                            let val = rec[col] ?? '-';
                            if (col === 'id' && (issueType.startsWith('properties') || issueType === 'movein_no_bad')) {
                                val = `<a href="#/property/${val}" class="text-primary">${val}</a>`;
                            }
                            html += `<td>${val}</td>`;
                        });
                        html += '</tr>';
                    });
                    html += '</tbody></table>';
                    html += `<p class="text-muted small mt-2">${records.length} record(s) found.</p>`;
                    tableContainer.innerHTML = html;

                    // Scroll to detail card
                    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
                } catch (err) {
                    tableContainer.innerHTML = '<p class="text-danger">Error loading details.</p>';
                }
            };

App.loadBondTypes = async function () {
                const container = document.getElementById('bond-types-table-container');
                if (!container) return;

                try {
                    const result = await this.api('get_all_bond_types', {}, 'GET');
                    if (!result || !result.data) {
                        container.innerHTML = '<p class="text-muted">Failed to load bond types.</p>';
                        return;
                    }

                    const bondTypes = result.data;
                    if (bondTypes.length === 0) {
                        container.innerHTML = '<p class="text-muted">No bond types configured. Click "Create New Bond Type" to add one.</p>';
                        return;
                    }

                    let tableHTML = `
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th scope="col">Code</th>
                                    <th scope="col">Display Name</th>
                                    <th scope="col" class="text-end">Total Amount</th>
                                    <th scope="col" class="text-end">Non-Refundable</th>
                                    <th scope="col" class="text-center">Status</th>
                                    <th scope="col" class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>`;

                    bondTypes.forEach(bt => {
                        const statusBadge = Number(bt.active) === 1
                            ? '<span class="badge bg-success">Active</span>'
                            : '<span class="badge bg-secondary">Inactive</span>';
                        
                        tableHTML += `
                            <tr data-id="${bt.id}">
                                <td><code>${this.sanitizeHTML(bt.code)}</code></td>
                                <td>${this.sanitizeHTML(bt.display_name)}</td>
                                <td class="text-end">${this.formatCurrency(bt.total_amount)}</td>
                                <td class="text-end">${this.formatCurrency(bt.non_refundable_amount)}</td>
                                <td class="text-center">${statusBadge}</td>
                                <td class="text-center">
                                    <button class="btn btn-sm btn-outline-primary edit-bond-type-btn" aria-label="Edit bond type" title="Edit bond type" data-id="${bt.id}"><i class="bi bi-pencil"></i></button>
                                    <button class="btn btn-sm btn-outline-${Number(bt.active) === 1 ? 'warning' : 'success'} toggle-bond-status-btn" data-id="${bt.id}" data-active="${bt.active}">
                                        <i class="bi bi-${Number(bt.active) === 1 ? 'x-circle' : 'check-circle'}"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger delete-bond-type-btn" aria-label="Delete bond type" title="Delete bond type" data-id="${bt.id}"><i class="bi bi-trash"></i></button>
                                </td>
                            </tr>`;
                    });

                    tableHTML += '</tbody></table>';
                    container.innerHTML = tableHTML;

                    // Attach event handlers
                    container.querySelectorAll('.edit-bond-type-btn').forEach(btn => {
                        btn.addEventListener('click', () => {
                            // @ts-ignore
                            const id = btn.dataset.id;
                            const bondType = bondTypes.find(bt => String(bt.id) === String(id));
                            this.showBondTypeModal(bondType);
                        });
                    });

                    container.querySelectorAll('.toggle-bond-status-btn').forEach(btn => {
                        btn.addEventListener('click', async () => {
                            // @ts-ignore
                            const id = btn.dataset.id;
                            // @ts-ignore
                            const currentActive = btn.dataset.active;
                            const action = Number(currentActive) === 1 ? 'deactivate' : 'activate';
                            
                            if (!await App.notify.confirm(`Are you sure you want to ${action} this bond type?`)) return;

                            const result = await this.api('toggle_bond_type_status', { id }, 'POST');
                            if (result) {
                                this.showNotification(result.message, 'success');
                                this.loadBondTypes();
                            }
                        });
                    });

                    container.querySelectorAll('.delete-bond-type-btn').forEach(btn => {
                        btn.addEventListener('click', async () => {
                            // @ts-ignore
                            const id = btn.dataset.id;
                            const bondType = bondTypes.find(bt => String(bt.id) === String(id));
                            
                            if (!await App.notify.confirm(`Are you sure you want to delete "${bondType.display_name}"?\n\nThis action cannot be undone. If this bond type has been used in payments, deletion will be prevented.`)) return;

                            const result = await this.api('delete_bond_type', { id }, 'POST');
                            if (result) {
                                this.showNotification(result.message, 'success');
                                this.loadBondTypes();
                            }
                        });
                    });

                } catch (_) {
                    container.innerHTML = '<p class="text-danger">Error loading bond types.</p>';
                }
            };

App.showBondTypeModal = function (bondType = null) {
                const isEdit = bondType !== null;
                const modalId = 'bond-type-modal';
                
                const body = `
                    <form id="bond-type-form">
                        <input type="hidden" name="id" value="${isEdit ? bondType.id : ''}">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Code <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="code" value="${isEdit ? this.sanitizeHTML(bondType.code) : ''}" required maxlength="64" ${isEdit ? 'readonly' : ''}>
                                <small class="text-muted">Unique identifier (e.g., interior, exterior). Cannot be changed after creation.</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Display Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="display_name" value="${isEdit ? this.sanitizeHTML(bondType.display_name) : ''}" required maxlength="128">
                                <small class="text-muted">Human-readable name (e.g., Interior Construction Bond)</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Total Amount (?) <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" class="form-control" name="total_amount" value="${isEdit ? bondType.total_amount : ''}" required min="0">
                                <small class="text-muted">Full bond amount charged to property owner</small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Non-Refundable Amount (?) <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" class="form-control" name="non_refundable_amount" value="${isEdit ? bondType.non_refundable_amount : ''}" required min="0">
                                <small class="text-muted">Amount that will NOT be refunded (processing fee)</small>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="active" id="bond-type-active" ${isEdit && Number(bondType.active) === 1 ? 'checked' : (!isEdit ? 'checked' : '')}>
                                    <label class="form-check-label" for="bond-type-active">Active (available for selection in POS)</label>
                                </div>
                            </div>
                        </div>
                    </form>
                `;

                this.renderModal({
                    id: modalId,
                    title: isEdit ? `Edit Bond Type: ${bondType.display_name}` : 'Create New Bond Type',
                    body,
                    footer: `
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" form="bond-type-form" class="btn btn-primary">${isEdit ? 'Update' : 'Create'} Bond Type</button>
                    `
                });

                const form = document.getElementById('bond-type-form');
                form.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    
                    // @ts-ignore
                    const formData = new FormData(form);

                    // @ts-ignore
                    const code = (formData.get('code') || '').trim();
                    // @ts-ignore
                    const displayName = (formData.get('display_name') || '').trim();
                    const totalAmountStr = (formData.get('total_amount') || '').toString().trim();
                    const nonRefundableStr = (formData.get('non_refundable_amount') || '').toString().trim();

                    // Validation with specific error messages
                    if (!code) {
                        App.notify.warning('Code is required.');
                        return;
                    }
                    
                    if (!displayName) {
                        App.notify.warning('Display name is required.');
                        return;
                    }
                    
                    if (!totalAmountStr) {
                        App.notify.warning('Total amount is required.');
                        return;
                    }

                    const totalAmount = parseFloat(totalAmountStr);
                    const nonRefundable = nonRefundableStr === '' ? 0 : parseFloat(nonRefundableStr);

                    if (isNaN(totalAmount) || totalAmount <= 0) {
                        App.notify.warning('Total amount must be a valid number greater than 0.');
                        return;
                    }

                    if (isNaN(nonRefundable) || nonRefundable < 0 || nonRefundable > totalAmount) {
                        App.notify.warning('Non-refundable amount must be a valid number between 0 and the total amount.');
                        return;
                    }

                    // Send FormData so PHP receives fields in $_POST
                    const result = await this.api('save_bond_type', formData, 'POST');
                    if (result && result.status === 'success') {
                        this.showNotification(result.message, 'success');
                        // Close modal only on success
                        const modalElement = document.getElementById(modalId);
                        const modalInstance = bootstrap.Modal.getInstance(modalElement);
                        if (modalInstance) {
                            modalInstance.hide();
                        }
                        this.loadBondTypes();
                    }
                });
            };

App.loadIntegrations = async function () {
                const cards = document.getElementById('integrations-cards');
                const grid = document.getElementById('integrations-health-grid');
                if (!cards) return;
                cards.innerHTML = `<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm me-2"></span>Loading integrations…</div>`;
                const res = await this.api('get_integrations', {}, 'GET', false);
                if (!res || res.status !== 'success') {
                    cards.innerHTML = `<div class="alert alert-danger mb-0">Could not load integrations.</div>`;
                    return;
                }
                this._integrations = res.providers || [];
                this._integrationsLoaded = true;
                if (grid) grid.innerHTML = this._integrations.map(p => this.renderIntegrationHealth(p)).join('');
                cards.innerHTML = this._integrations.map(p => this.renderIntegrationCard(p)).join('') ||
                    '<div class="text-muted">No integrations available.</div>';
                this.wireIntegrationCards();
            };

App._integrationIsConfigured = function (p) {
                const requiredSecrets = (p.fields || []).filter(f => f.secret && !f.optional);
                return requiredSecrets.length
                    ? requiredSecrets.every(f => f.is_set)
                    : (p.fields || []).some(f => f.is_set);
            };

App.renderIntegrationHealth = function (p) {
                const test = p.test || {};
                const configured = this._integrationIsConfigured(p);
                let badge;
                if (!configured) badge = '<span class="badge bg-secondary">Not configured</span>';
                else if (test.ok === true) badge = '<span class="badge bg-success">Connected</span>';
                else if (test.ok === false) badge = '<span class="badge bg-danger">Test failed</span>';
                else badge = '<span class="badge bg-warning text-dark">Configured</span>';
                return `<div class="col-6 col-md-3">
                    <div class="card h-100"><div class="card-body py-3 text-center">
                        <i class="bi bi-${this.sanitizeHTML(p.icon || 'plug')} fs-4 d-block mb-1 text-primary"></i>
                        <div class="fw-semibold small mb-1">${this.sanitizeHTML(p.label)}</div>
                        ${badge}
                    </div></div>
                </div>`;
            };

App.renderIntegrationCard = function (p) {
                const modeSwitch = p.has_mode ? `
                    <div class="mb-3">
                        <label class="form-label form-label-sm d-block mb-1">Environment</label>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Environment">
                            <input type="radio" class="btn-check" name="int-${this.sanitizeHTML(p.key)}-mode" id="int-${this.sanitizeHTML(p.key)}-mode-test" value="test" ${p.mode !== 'live' ? 'checked' : ''} data-mode>
                            <label class="btn btn-outline-secondary" for="int-${this.sanitizeHTML(p.key)}-mode-test">Test</label>
                            <input type="radio" class="btn-check" name="int-${this.sanitizeHTML(p.key)}-mode" id="int-${this.sanitizeHTML(p.key)}-mode-live" value="live" ${p.mode === 'live' ? 'checked' : ''} data-mode>
                            <label class="btn btn-outline-danger" for="int-${this.sanitizeHTML(p.key)}-mode-live">Live</label>
                        </div>
                        <small class="text-muted d-block mt-1">Test and Live use separate keys. Switching reloads the keys for that environment.</small>
                    </div>` : '';

                const fieldsHtml = (p.fields || []).map(f => this.renderIntegrationField(p, f)).join('');
                const smtpTestField = (p.key === 'smtp' && p.testable)
                    ? `<div class="col-md-6">
                           <label class="form-label form-label-sm">Send test email to <span class="text-muted">(optional)</span></label>
                           <input type="email" class="form-control form-control-sm" data-test-email placeholder="you@example.com">
                       </div>`
                    : '';

                const test = p.test || {};
                const lastTest = test.at
                    ? `<small class="text-muted d-block mt-2">Last test: ${this.sanitizeHTML(test.at)} — ${test.ok ? '<span class="text-success fw-semibold">OK</span>' : '<span class="text-danger fw-semibold">Failed</span>'}${test.message ? ' · ' + this.sanitizeHTML(test.message) : ''}</small>`
                    : '';

                return `<div class="card mb-3" data-provider="${this.sanitizeHTML(p.key)}">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <strong><i class="bi bi-${this.sanitizeHTML(p.icon || 'plug')} me-1"></i>${this.sanitizeHTML(p.label)}</strong>
                        ${p.docs_url ? `<a href="${this.sanitizeHTML(p.docs_url)}" target="_blank" rel="noopener" class="small text-decoration-none">Docs <i class="bi bi-box-arrow-up-right"></i></a>` : ''}
                    </div>
                    <div class="card-body">
                        <p class="text-muted small">${this.sanitizeHTML(p.description || '')}</p>
                        ${modeSwitch}
                        <div class="row g-3">${fieldsHtml}${smtpTestField}</div>
                        <div class="mt-3 d-flex align-items-center gap-2 flex-wrap">
                            <button class="btn btn-primary btn-sm" data-int-save><i class="bi bi-check-lg me-1"></i>Save</button>
                            ${p.testable ? `<button class="btn btn-outline-secondary btn-sm" data-int-test><i class="bi bi-plug me-1"></i>Test Connection</button>` : ''}
                            <span class="small ms-1" data-int-status role="status" aria-live="polite"></span>
                        </div>
                        ${lastTest}
                    </div>
                </div>`;
            };

App.renderIntegrationField = function (p, f) {
                const id = `int-${p.key}-${f.name}`;
                const df = this.sanitizeHTML(f.name);
                if (f.type === 'select') {
                    const opts = (f.options || []).map(o =>
                        `<option value="${this.sanitizeHTML(o)}" ${f.value === o ? 'selected' : ''}>${this.sanitizeHTML(String(o).toUpperCase())}</option>`).join('');
                    return `<div class="col-md-6">
                        <label class="form-label form-label-sm" for="${id}">${this.sanitizeHTML(f.label)}</label>
                        <select class="form-select form-select-sm" id="${id}" data-field="${df}">${opts}</select>
                    </div>`;
                }
                const setBadge = f.is_set
                    ? '<span class="badge bg-success-subtle text-success ms-1">Configured</span>'
                    : '<span class="badge bg-secondary-subtle text-secondary ms-1">Not set</span>';
                // Required fields carry what the Save button needs to say what is missing (HOAPH-INT-SAVE).
                const reqAttrs = f.required
                    ? ` data-required="1" data-label="${this.sanitizeHTML(f.label)}" data-is-set="${f.is_set ? '1' : '0'}" aria-required="true"`
                    : '';
                if (f.secret) {
                    const ph = f.is_set ? `••••••${this.sanitizeHTML(f.last4 || '')}` : this.sanitizeHTML(f.placeholder || '');
                    return `<div class="col-md-6">
                        <label class="form-label form-label-sm" for="${id}">${this.sanitizeHTML(f.label)}${f.optional ? ' <span class="text-muted">(optional)</span>' : ''}${setBadge}</label>
                        <div class="input-group input-group-sm">
                            <input type="password" class="form-control" id="${id}" data-field="${df}" data-secret="1"${reqAttrs} placeholder="${ph}" autocomplete="new-password">
                            <button class="btn btn-outline-secondary" type="button" data-toggle-visibility tabindex="-1" aria-label="Show or hide value" title="Show or hide value"><i class="bi bi-eye"></i></button>
                        </div>
                        ${f.is_set ? '<small class="text-muted">Leave blank to keep the current value.</small>' : ''}
                    </div>`;
                }
                return `<div class="col-md-6">
                    <label class="form-label form-label-sm" for="${id}">${this.sanitizeHTML(f.label)}${f.is_set ? setBadge : ''}</label>
                    <input type="text" class="form-control form-control-sm" id="${id}" data-field="${df}"${reqAttrs} value="${this.sanitizeHTML(f.value || '')}" placeholder="${this.sanitizeHTML(f.placeholder || '')}">
                </div>`;
            };

App.wireIntegrationCards = function () {
                document.querySelectorAll('#integrations-cards [data-provider]').forEach(card => {
                    const provider = card.dataset.provider;
                    card.querySelectorAll('[data-toggle-visibility]').forEach(btn => {
                        btn.addEventListener('click', () => {
                            const input = btn.closest('.input-group').querySelector('input');
                            const icon = btn.querySelector('i');
                            if (input.type === 'password') { input.type = 'text'; icon.className = 'bi bi-eye-slash'; }
                            else { input.type = 'password'; icon.className = 'bi bi-eye'; }
                        });
                    });
                    card.querySelectorAll('[data-mode]').forEach(radio => {
                        radio.addEventListener('change', () => {
                            if (radio.checked) this.saveIntegrationMode(provider, radio.value);
                        });
                    });
                    card.querySelectorAll('[data-required="1"]').forEach(el => {
                        el.addEventListener('input', () => { el.classList.remove('is-invalid'); el.removeAttribute('aria-invalid'); });
                    });
                    card.querySelector('[data-int-save]')?.addEventListener('click', () => this.handleSaveIntegration(provider, card));
                    card.querySelector('[data-int-test]')?.addEventListener('click', () => this.handleTestIntegration(provider, card));
                });
            };

App._collectIntegrationFields = function (card) {
                const fields = {};
                card.querySelectorAll('[data-field]').forEach(el => {
                    // Skip untouched secret inputs so we never overwrite with a blank.
                    if (el.dataset.secret === '1' && el.value.trim() === '') return;
                    fields[el.dataset.field] = el.value;
                });
                return fields;
            };

App.saveIntegrationMode = async function (provider, mode) {
                const res = await this.api('save_integration', { provider, mode, fields: {} }, 'POST', false);
                if (res && res.status === 'success') this.loadIntegrations();
            };

// What an empty Save must tell the officer, decided in the browser so no request (and nothing
// that could start a checkout) is made: the required boxes that are blank and have no stored value.
App._integrationSaveCheck = function (card, fields) {
                const missing = [];
                card.querySelectorAll('[data-required="1"]').forEach(el => {
                    const blank = el.value.trim() === '';
                    el.classList.remove('is-invalid');
                    el.removeAttribute('aria-invalid');
                    if (blank && el.dataset.isSet !== '1') missing.push(el);
                });
                const typed = Object.keys(fields).some(k => {
                    const el = card.querySelector(`[data-field="${k}"]`);
                    return el && el.tagName !== 'SELECT' && String(fields[k]).trim() !== '';
                });
                return { missing, typed };
            };

App.handleSaveIntegration = async function (provider, card) {
                const btn = card.querySelector('[data-int-save]');
                const status = card.querySelector('[data-int-status]');
                const modeEl = card.querySelector('[data-mode]:checked');
                const fields = this._collectIntegrationFields(card);
                const payload = { provider, fields };
                if (modeEl) payload.mode = modeEl.value;
                const showStatus = (cls, icon, text) => {
                    if (status) status.innerHTML = `<span class="${cls}"><i class="bi bi-${icon}"></i> ${this.sanitizeHTML(text)}</span>`;
                };

                const check = this._integrationSaveCheck(card, fields);
                const hasRequiredBoxes = card.querySelector('[data-required="1"]') !== null;
                if (hasRequiredBoxes && !check.typed) {
                    if (check.missing.length) {
                        check.missing.forEach(el => { el.classList.add('is-invalid'); el.setAttribute('aria-invalid', 'true'); });
                        const labels = check.missing.map(el => el.dataset.label);
                        const env = modeEl ? ` (${modeEl.value} mode)` : '';
                        showStatus('text-danger', 'x-circle', `Nothing was saved. Enter the ${labels.join(' and the ')} for ${card.querySelector('.card-header strong')?.textContent.trim() || provider}${env} first.`);
                        check.missing[0].focus();
                    } else {
                        showStatus('text-muted', 'info-circle', 'Nothing to save: type a new value to replace a stored one.');
                    }
                    return;
                }

                btn.disabled = true;
                const orig = btn.innerHTML;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
                if (status) status.innerHTML = '';
                const res = await this.api('save_integration', payload, 'POST', false);
                btn.disabled = false;
                btn.innerHTML = orig;
                if (res && res.status === 'success') {
                    const stillNeeded = Array.isArray(res.missing) && res.missing.length > 0;
                    this.showNotification(res.message || 'Saved.', stillNeeded ? 'warning' : 'success');
                    this.loadIntegrations();
                } else {
                    const why = (res && res.message) ? res.message : (this._lastApiError || 'The server did not accept the save.');
                    showStatus('text-danger', 'x-circle', why);
                }
            };

App.handleTestIntegration = async function (provider, card) {
                const btn = card.querySelector('[data-int-test]');
                const status = card.querySelector('[data-int-status]');
                const testEmailEl = card.querySelector('[data-test-email]');
                const payload = { provider };
                if (testEmailEl && testEmailEl.value.trim()) payload.test_email = testEmailEl.value.trim();
                btn.disabled = true;
                const orig = btn.innerHTML;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Testing…';
                if (status) status.innerHTML = '';
                const res = await this.api('test_integration', payload, 'POST', false);
                btn.disabled = false;
                btn.innerHTML = orig;
                if (res && res.status === 'success' && res.ok) {
                    if (status) status.innerHTML = `<span class="text-success"><i class="bi bi-check-circle"></i> ${this.sanitizeHTML(res.message || 'Connected')}</span>`;
                    this.showNotification(res.message || 'Connection OK.', 'success');
                } else if (status) {
                    const msg = (res && res.message) ? res.message : (this._lastApiError || 'Test failed');
                    status.innerHTML = `<span class="text-danger"><i class="bi bi-x-circle"></i> ${this.sanitizeHTML(msg)}</span>`;
                }
                // Refresh health badges to reflect the new last-test result.
                this.loadIntegrations();
            };

App.loadAdminSessions = async function () {
                this._adminSessionsLoaded = true;
                const body = document.getElementById('admin-sessions-body');
                if (!body) return;
                body.innerHTML = `<tr><td colspan="6" class="text-center text-muted py-3"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</td></tr>`;
                const res = await this.api('get_active_sessions', {}, 'GET', false);
                if (!res || res.status !== 'success') {
                    body.innerHTML = `<tr><td colspan="6" class="text-center text-danger py-3">Could not load users.</td></tr>`;
                    return;
                }
                const rows = res.data || [];
                body.innerHTML = rows.map(u => {
                    const online = u.online_now
                        ? '<span class="badge bg-success"><i class="bi bi-circle-fill me-1" style="font-size:.5rem"></i>Online</span>'
                        : '<span class="badge bg-secondary-subtle text-secondary">Offline</span>';
                    const locked = u.is_locked ? ' <span class="badge bg-danger">Locked</span>' : '';
                    const forceBtn = u.is_self
                        ? '<span class="text-muted small">You</span>'
                        : `<button class="btn btn-sm btn-outline-danger" data-force-logout data-user-id="${u.id}" data-username="${this.sanitizeHTML(u.username)}"><i class="bi bi-box-arrow-right me-1"></i>Force logout</button>`;
                    return `<tr>
                        <td>${this.sanitizeHTML(u.full_name || u.username)}<div class="small text-muted">${this.sanitizeHTML(u.username)} · ${this.sanitizeHTML(u.role)}${locked}</div></td>
                        <td>${online}</td>
                        <td class="small">${u.last_active ? this.sanitizeHTML(u.last_active) : '<span class="text-muted">—</span>'}</td>
                        <td class="small">${u.last_login_at ? this.sanitizeHTML(u.last_login_at) : '<span class="text-muted">—</span>'}</td>
                        <td class="text-center">${u.login_count}</td>
                        <td class="text-end">${forceBtn}</td>
                    </tr>`;
                }).join('') || `<tr><td colspan="6" class="text-center text-muted py-3">No users found.</td></tr>`;

                body.querySelectorAll('[data-force-logout]').forEach(btn => {
                    btn.addEventListener('click', () => this.confirmForceLogout(parseInt(btn.dataset.userId, 10), btn.dataset.username));
                });
            };

App.confirmForceLogout = function (userId, username) {
                this.renderModal({
                    id: 'force-logout-modal',
                    title: '<i class="bi bi-exclamation-triangle text-warning me-2"></i>Force Logout',
                    body: `<p class="mb-0">Sign out <strong>${this.sanitizeHTML(username)}</strong> from all devices? They will be logged out on their next action and must sign in again.</p>`,
                    footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                             <button type="button" class="btn btn-danger" id="confirm-force-logout-btn"><i class="bi bi-box-arrow-right me-1"></i>Force Logout</button>`,
                    size: 'md'
                });
                document.getElementById('confirm-force-logout-btn')?.addEventListener('click', async () => {
                    const res = await this.api('force_logout_user', { user_id: userId }, 'POST', false);
                    bootstrap.Modal.getInstance(document.getElementById('force-logout-modal'))?.hide();
                    if (res && res.status === 'success') {
                        this.showNotification(res.message || 'User signed out.', 'success');
                        this.loadAdminSessions();
                    }
                });
            };

App.loadAdminActivity = async function () {
                const body = document.getElementById('admin-activity-body');
                if (!body) return;
                body.innerHTML = `<tr><td colspan="4" class="text-center text-muted py-3"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</td></tr>`;
                const filter = (document.getElementById('admin-activity-filter')?.value || '').trim();
                const res = await this.api('get_admin_activity', { limit: 50, filter }, 'GET', false);
                if (!res || res.status !== 'success') {
                    body.innerHTML = `<tr><td colspan="4" class="text-center text-danger py-3">Could not load activity.</td></tr>`;
                    return;
                }
                const rows = res.data || [];
                body.innerHTML = rows.map(r => `<tr>
                        <td class="small text-nowrap">${this.sanitizeHTML(r.created_at || '')}</td>
                        <td class="small">${this.sanitizeHTML(r.actor || 'System')}</td>
                        <td><span class="badge bg-primary-subtle text-primary">${this.sanitizeHTML(r.action || '')}</span></td>
                        <td class="small">${this.sanitizeHTML(r.details || '')}</td>
                    </tr>`).join('') || `<tr><td colspan="4" class="text-center text-muted py-3">No activity found.</td></tr>`;
            };

App.handleImport = async function (e) {
                e.preventDefault();
                const form = e.target;
                const formData = new FormData(form);
                const fileInput = form.querySelector('input[type="file"]');
                // @ts-ignore
                const importType = (formData.get('import_type') || '').trim();

                if (!importType) { App.notify.warning('Select an import type.'); return; }
                if (!fileInput?.files?.length) { App.notify.warning('Please select a CSV or XLSX file to upload.'); return; }

                const file = fileInput.files[0];
                if (!/\.(csv|xlsx)$/i.test(file.name)) {
                    { App.notify.warning('Invalid file type. Please upload a .csv or .xlsx file.'); return; }
                }

                // Normalize field names for the backend (expects import_file + import_type)
                formData.delete('import_file');
                formData.append('import_file', file);
                formData.set('import_type', importType);

                // Clear cached datasets so views will refetch after import
                const resetTargets = {
                    properties: () => { if (this.propertiesState) this.propertiesState.allData = []; },
                    owners: () => { if (this.ownersState) this.ownersState.allData = []; },
                    payments: () => { if (this.paymentsState) this.paymentsState.allData = []; },
                    expenses: () => { if (this.expensesState) this.expensesState.allData = []; },
                    car_stickers: () => { if (this.carStickersState) this.carStickersState.allData = []; }
                };
                if (resetTargets[importType]) resetTargets[importType]();

                const result = await this.api('import_data', formData, 'POST');
                if (result) {
                    App.notify.success(result.message || 'Import completed.');
                    form.reset();
                }
            };

App.handleDownloadImportTemplate = async function (importType) {
                if (!importType) { App.notify.warning('Pick an import type before downloading a template.'); return; }
                const result = await this.api('get_import_template', { import_type: importType }, 'GET');
                if (!result) { App.notify.warning('Template could not be generated.'); return; }

                // API returns a CSV stream (Response). Handle both Response and potential JSON fallbacks.
                if (typeof Response !== 'undefined' && result instanceof Response) {
                    if (!result.ok) { App.notify.warning('Template could not be generated.'); return; }
                    const blob = await result.blob();
                    const url = URL.createObjectURL(blob);
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = `${importType}_template.csv`;
                    document.body.appendChild(link);
                    link.click();
                    link.remove();
                    URL.revokeObjectURL(url);
                    return;
                }

                if (!result.template) {
                    { App.notify.warning(result?.message || 'Template could not be generated.'); return; }
                }

                const blob = new Blob([result.template], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const link = document.createElement('a');
                link.href = url;
                link.download = `${importType}_template.csv`;
                document.body.appendChild(link);
                link.click();
                link.remove();
                URL.revokeObjectURL(url);
            };

App.getModuleSettingsSchema = function () {
                return [
                    { module: 'payments', label: 'Payments', icon: 'receipt-cutoff', settings: [
                        { key: 'mod_payments_default_method', label: 'Default Payment Method', type: 'select', lookup: 'payment_method', default: 'Cash', desc: 'Pre-selected method on new payments' },
                        { key: 'mod_payments_require_reference', label: 'Require reference # for electronic payments', type: 'toggle', default: '1', desc: 'Force reference number for GCash, Bank Transfer, etc.' },
                        { key: 'mod_payments_allow_backdate', label: 'Allow backdated payments', type: 'toggle', default: '1', desc: 'Let cashiers enter past-dated payments' },
                        { key: 'mod_payments_max_backdate_days', label: 'Max backdate (days)', type: 'number', default: '90', desc: 'Maximum days in the past for payment date', min: 0, max: 365 },
                    ]},
                    { module: 'properties', label: 'Properties', icon: 'building', settings: [
                        { key: 'mod_properties_require_model', label: 'Require house model', type: 'toggle', default: '0', desc: 'Make house model mandatory on new properties' },
                        { key: 'mod_properties_default_status', label: 'Default status for new properties', type: 'select', lookup: 'property_status', default: 'Vacant', desc: 'Auto-set status on newly created properties' },
                        { key: 'mod_properties_show_map', label: 'Show map/block layout', type: 'toggle', default: '1', desc: 'Display visual block layout on properties page' },
                    ]},
                    { module: 'violations', label: 'Violations', icon: 'exclamation-octagon', settings: [
                        { key: 'mod_violations_require_photo', label: 'Require photo evidence', type: 'toggle', default: '0', desc: 'Make photo attachment mandatory' },
                        { key: 'mod_violations_default_fine', label: 'Default fine amount (?)', type: 'number', default: '500', desc: 'Pre-filled fine amount on new violations', min: 0 },
                        { key: 'mod_violations_auto_escalate_days', label: 'Auto-escalate after (days)', type: 'number', default: '0', desc: 'Auto-escalate unresolved violations (0 = disabled)', min: 0, max: 365 },
                        { key: 'mod_violations_grace_period_days', label: 'Grace period (days)', type: 'number', default: '7', desc: 'Days before violation becomes active', min: 0 },
                    ]},
                    { module: 'announcements', label: 'Announcements', icon: 'megaphone', settings: [
                        { key: 'mod_announcements_default_priority', label: 'Default priority', type: 'select', lookup: 'announcement_priority', default: 'normal', desc: 'Pre-selected priority for new announcements' },
                        { key: 'mod_announcements_auto_expire_days', label: 'Auto-expire after (days)', type: 'number', default: '0', desc: 'Auto-archive announcements after N days (0 = never)', min: 0 },
                        { key: 'mod_announcements_require_category', label: 'Require category', type: 'toggle', default: '0', desc: 'Make category field mandatory' },
                    ]},
                    { module: 'events', label: 'Events', icon: 'calendar-event', settings: [
                        { key: 'mod_events_allow_recurring', label: 'Allow recurring events', type: 'toggle', default: '1', desc: 'Enable recurring event scheduling' },
                        { key: 'mod_events_default_category', label: 'Default category', type: 'select', lookup: 'event_category', default: 'general', desc: 'Pre-selected category for new events' },
                        { key: 'mod_events_require_end_date', label: 'Require end date', type: 'toggle', default: '0', desc: 'Make end date mandatory' },
                        { key: 'mod_events_max_rsvp_default', label: 'Default max RSVP', type: 'number', default: '0', desc: 'Default attendee limit (0 = unlimited)', min: 0 },
                    ]},
                    { module: 'bookings', label: 'Facility Booking', icon: 'calendar-check', settings: [
                        { key: 'mod_bookings_advance_days', label: 'Max advance booking (days)', type: 'number', default: '60', desc: 'How far ahead users can book', min: 1, max: 365 },
                        { key: 'mod_bookings_allow_same_day', label: 'Allow same-day booking', type: 'toggle', default: '1', desc: 'Let users book for today' },
                        { key: 'mod_bookings_auto_approve', label: 'Auto-approve bookings', type: 'toggle', default: '0', desc: 'Skip admin approval for new bookings' },
                        { key: 'mod_bookings_max_duration_hours', label: 'Max duration (hours)', type: 'number', default: '8', desc: 'Maximum booking duration in hours', min: 1, max: 24 },
                    ]},
                    { module: 'inventory', label: 'Inventory', icon: 'box-seam', settings: [
                        { key: 'mod_inventory_low_stock_threshold', label: 'Low stock alert threshold', type: 'number', default: '5', desc: 'Alert when quantity falls below this', min: 1 },
                        { key: 'mod_inventory_track_depreciation', label: 'Track depreciation', type: 'toggle', default: '0', desc: 'Enable asset depreciation tracking' },
                    ]},
                    { module: 'expenses', label: 'Expenses', icon: 'wallet2', settings: [
                        { key: 'mod_expenses_require_receipt', label: 'Require receipt/attachment', type: 'toggle', default: '0', desc: 'Make receipt upload mandatory' },
                        { key: 'mod_expenses_budget_warning_pct', label: 'Budget warning threshold (%)', type: 'number', default: '80', desc: 'Show warning when budget usage exceeds this', min: 50, max: 100 },
                    ]},
                    { module: 'maintenance', label: 'Maintenance', icon: 'tools', settings: [
                        { key: 'mod_maintenance_sla_urgent', label: 'SLA: Urgent (hours)', type: 'number', default: '4', desc: 'Target resolution time for urgent requests', min: 1 },
                        { key: 'mod_maintenance_sla_high', label: 'SLA: High (hours)', type: 'number', default: '24', desc: 'Target resolution time for high priority', min: 1 },
                        { key: 'mod_maintenance_sla_medium', label: 'SLA: Medium (hours)', type: 'number', default: '72', desc: 'Target resolution time for medium priority', min: 1 },
                        { key: 'mod_maintenance_sla_low', label: 'SLA: Low (hours)', type: 'number', default: '168', desc: 'Target resolution time for low priority', min: 1 },
                    ]},
                    { module: 'stickers', label: 'Car Stickers', icon: 'car-front-fill', settings: [
                        { key: 'mod_stickers_validity_months', label: 'Sticker validity (months)', type: 'number', default: '12', desc: 'How long a car sticker is valid', min: 1, max: 60 },
                        { key: 'mod_stickers_max_per_property', label: 'Max stickers per property', type: 'number', default: '3', desc: 'Limit stickers that can be issued per property', min: 1, max: 10 },
                    ]},
                    { module: 'communications', label: 'Messages', icon: 'envelope-fill', settings: [
                        { key: 'mod_comms_auto_archive_days', label: 'Auto-archive after (days)', type: 'number', default: '0', desc: 'Auto-archive old messages (0 = never)', min: 0 },
                    ]},
                    { module: 'weekly_reports', label: 'Weekly Reports', icon: 'journal-check', settings: [
                        { key: 'mod_reports_auto_generate', label: 'Auto-generate weekly report', type: 'toggle', default: '0', desc: 'Automatically generate report each week' },
                        { key: 'mod_reports_generate_day', label: 'Generate on day', type: 'select', options: [{key:'1',label:'Monday'},{key:'2',label:'Tuesday'},{key:'3',label:'Wednesday'},{key:'4',label:'Thursday'},{key:'5',label:'Friday'},{key:'6',label:'Saturday'},{key:'0',label:'Sunday'}], default: '1', desc: 'Day of week for auto-generation' },
                    ]},
                ];
            };

App.renderModuleSettingsTab = function () {
                const container = document.getElementById('module-settings-container');
                if (!container) return;
                const schema = this.getModuleSettingsSchema();
                container.innerHTML = schema.map(mod => {
                    const settingsHtml = mod.settings.map(s => {
                        const val = this.settings[s.key] ?? s.default;
                        let input = '';
                        if (s.type === 'toggle') {
                            input = `<div class="form-check form-switch"><input class="form-check-input mod-setting" type="checkbox" data-key="${s.key}" ${val === '1' || val === true ? 'checked' : ''}><label class="form-check-label small text-muted">${s.desc}</label></div>`;
                        } else if (s.type === 'number') {
                            input = `<div><input type="number" class="form-control form-control-sm mod-setting" data-key="${s.key}" value="${this.sanitizeHTML(val)}" min="${s.min ?? ''}" max="${s.max ?? ''}" style="width:100px;display:inline-block"> <span class="text-muted small">${s.desc}</span></div>`;
                        } else if (s.type === 'select' && s.lookup) {
                            input = `<div><select class="form-select form-select-sm mod-setting" data-key="${s.key}" style="width:200px;display:inline-block">${this.buildLookupOptionsHTML(s.lookup, val)}</select> <span class="text-muted small">${s.desc}</span></div>`;
                        } else if (s.type === 'select' && s.options) {
                            const opts = s.options.map(o => `<option value="${o.key}" ${val === o.key ? 'selected' : ''}>${o.label}</option>`).join('');
                            input = `<div><select class="form-select form-select-sm mod-setting" data-key="${s.key}" style="width:200px;display:inline-block">${opts}</select> <span class="text-muted small">${s.desc}</span></div>`;
                        } else {
                            input = `<div><input type="text" class="form-control form-control-sm mod-setting" data-key="${s.key}" value="${this.sanitizeHTML(val)}" style="width:200px;display:inline-block"> <span class="text-muted small">${s.desc}</span></div>`;
                        }
                        return `<div class="mb-2"><label class="form-label fw-semibold small mb-1">${s.label}</label>${input}</div>`;
                    }).join('');

                    return `<div class="col-lg-6">
                        <div class="card h-100">
                            <div class="card-header py-2 d-flex align-items-center gap-2">
                                <i class="bi bi-${mod.icon} text-primary"></i>
                                <strong>${mod.label}</strong>
                            </div>
                            <div class="card-body pt-2">${settingsHtml}</div>
                        </div>
                    </div>`;
                }).join('');
            };

App.saveAllModuleSettings = async function () {
                const btn = document.getElementById('save-all-module-settings-btn');
                if (!btn) return;
                const payload = {};
                document.querySelectorAll('.mod-setting').forEach(el => {
                    // @ts-ignore
                    const key = el.dataset.key;
                    // @ts-ignore
                    if (el.type === 'checkbox') { payload[key] = el.checked ? '1' : '0'; }
                    // @ts-ignore
                    else { payload[key] = el.value; }
                });
                // @ts-ignore
                btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';
                const result = await this.api('save_settings', payload, 'POST');
                // @ts-ignore
                btn.disabled = false; btn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save All Settings';
                if (result?.status === 'success') {
                    Object.keys(payload).forEach(k => this.settings[k] = payload[k]);
                    this.showToast('Module settings saved successfully.', 'success');
                } else {
                    this.showToast('Failed to save settings.', 'danger');
                }
            };

App.loadSoaTemplates = async function () {
                const container = document.getElementById('soa-tpl-container');
                if (!container) return;
                container.innerHTML = '<div class="text-center p-5 text-muted"><div class="spinner-border mb-2" role="status"><span class="visually-hidden">Loading templates\u2026</span></div><p class="mb-0">Loading SOA templates\u2026</p></div>';
                try {
                    const result = await this.api('get_soa_templates', {}, 'GET', false);
                    if (!result?.data) {
                        container.innerHTML = '<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i>Failed to load SOA templates. Please try again.</div>';
                        return;
                    }
                    this._soaTplData = result.data;
                    this._soaTplLoaded = true;
                    this.renderSoaTemplatesUI();
                } catch (e) {
                    container.innerHTML = `<div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i>${this.sanitizeHTML(e.message)}</div>`;
                }
            };

App.renderSoaTemplatesUI = function () {
                const container = document.getElementById('soa-tpl-container');
                if (!container) return;
                const canEdit = this.hasAccess('settings_edit');
                const templates = this._soaTplData;

                const tabs = [
                    { key: 'default', label: 'Default', icon: 'file-earmark-text', desc: 'Used for all SOAs unless overridden by a standing-specific template.' },
                    { key: 'delinquent', label: 'Delinquent Override', icon: 'exclamation-triangle', desc: 'Used instead of Default when the property is delinquent.' },
                    { key: 'on_terms', label: 'On Terms Override', icon: 'calendar-check', desc: 'Used instead of Default when the property is on payment terms.' },
                ];

                const getTemplate = (key) => templates.find(t => t.standing_type === key) || null;

                const buildFormFields = (tab, tpl) => {
                    const isOverride = tab.key !== 'default';
                    const hasData = !!tpl;
                    const pn1 = this.sanitizeHTML(tpl?.payment_note_line1 ?? '');
                    const pn2 = this.sanitizeHTML(tpl?.payment_note_line2 ?? '');

                    let reminderRows = '';
                    for (let i = 1; i <= 6; i++) {
                        const val = this.sanitizeHTML(tpl?.[`reminder_${i}`] ?? '');
                        reminderRows += `
                            <div class="col-12">
                                <label class="form-label small fw-semibold" for="soa-tpl-${tab.key}-r${i}">Reminder ${i}</label>
                                <textarea class="form-control form-control-sm soa-tpl-field" id="soa-tpl-${tab.key}-r${i}" data-field="reminder_${i}" rows="2" maxlength="500" ${!canEdit ? 'disabled' : ''} placeholder="${i === 1 ? 'e.g. This statement includes payments made until [payment_cutoff_date].' : 'Leave blank to omit this reminder.'}">${val}</textarea>
                                <div class="d-flex justify-content-between"><small class="text-muted">${i === 1 ? 'Use <code>[payment_cutoff_date]</code> as a placeholder.' : ''}</small><small class="text-muted soa-tpl-charcount" data-max="500">${val.length}/500</small></div>
                            </div>`;
                    }

                    const overrideNotice = isOverride && !hasData ? `
                        <div class="alert alert-info d-flex align-items-start gap-2 mb-3" role="alert">
                            <i class="bi bi-info-circle-fill fs-5 mt-1" aria-hidden="true"></i>
                            <div>
                                <strong>No override configured.</strong> Properties with this standing currently use the Default template.
                                ${canEdit ? 'Fill in the fields below and save to create an override.' : ''}
                            </div>
                        </div>` : '';

                    return `
                        ${overrideNotice}
                        <fieldset ${!canEdit ? 'disabled' : ''}>
                            <div class="card mb-3">
                                <div class="card-header py-2"><strong><i class="bi bi-chat-square-text me-1"></i> Payment Note</strong>
                                    <small class="text-muted ms-2">Displayed above the reminders section on the SOA PDF (max 80 chars each).</small>
                                </div>
                                <div class="card-body">
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold" for="soa-tpl-${tab.key}-pn1">Line 1</label>
                                            <input type="text" class="form-control form-control-sm soa-tpl-field" id="soa-tpl-${tab.key}-pn1" data-field="payment_note_line1" value="${pn1}" maxlength="80" ${!canEdit ? 'disabled' : ''}>
                                            <small class="text-muted soa-tpl-charcount" data-max="80">${pn1.length}/80</small>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label small fw-semibold" for="soa-tpl-${tab.key}-pn2">Line 2</label>
                                            <input type="text" class="form-control form-control-sm soa-tpl-field" id="soa-tpl-${tab.key}-pn2" data-field="payment_note_line2" value="${pn2}" maxlength="80" ${!canEdit ? 'disabled' : ''}>
                                            <small class="text-muted soa-tpl-charcount" data-max="80">${pn2.length}/80</small>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="card mb-3">
                                <div class="card-header py-2"><strong><i class="bi bi-list-ol me-1"></i> Reminders</strong>
                                    <small class="text-muted ms-2">Numbered items shown under "Important Reminder:" (blank items are skipped).</small>
                                </div>
                                <div class="card-body">
                                    <div class="row g-3">${reminderRows}</div>
                                </div>
                            </div>
                        </fieldset>
                        ${canEdit ? `
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <button class="btn btn-primary btn-sm soa-tpl-save-btn" data-standing="${tab.key}">
                                <i class="bi bi-check-lg me-1"></i>Save ${tab.label}
                            </button>
                            <button class="btn btn-outline-secondary btn-sm soa-tpl-preview-btn" data-standing="${tab.key}">
                                <i class="bi bi-eye me-1"></i>Preview PDF
                            </button>
                            ${isOverride && hasData ? `<button class="btn btn-outline-danger btn-sm soa-tpl-delete-btn" data-standing="${tab.key}"><i class="bi bi-trash me-1"></i>Remove Override</button>` : ''}
                            <span class="text-muted small soa-tpl-save-status" data-standing="${tab.key}"></span>
                        </div>` : ''}`;
                };

                const tabNavItems = tabs.map((tab, i) => `
                    <li class="nav-item" role="presentation">
                        <button class="nav-link ${i === 0 ? 'active' : ''}" id="soa-tpl-tab-${tab.key}" data-bs-toggle="pill" data-bs-target="#soa-tpl-pane-${tab.key}" type="button" role="tab" aria-controls="soa-tpl-pane-${tab.key}" aria-selected="${i === 0}">
                            <i class="bi bi-${tab.icon} me-1"></i>${tab.label}
                            ${tab.key !== 'default' && getTemplate(tab.key) ? '<span class="badge bg-success ms-1" title="Override active">Active</span>' : ''}
                        </button>
                    </li>`).join('');

                const tabPanes = tabs.map((tab, i) => `
                    <div class="tab-pane fade ${i === 0 ? 'show active' : ''}" id="soa-tpl-pane-${tab.key}" role="tabpanel" aria-labelledby="soa-tpl-tab-${tab.key}">
                        <p class="text-muted small mb-3"><i class="bi bi-info-circle me-1"></i>${tab.desc}</p>
                        ${buildFormFields(tab, getTemplate(tab.key))}
                    </div>`).join('');

                container.innerHTML = `
                    <ul class="nav nav-pills mb-3" id="soaTplTabs" role="tablist">${tabNavItems}</ul>
                    <div class="tab-content" id="soaTplTabContent">${tabPanes}</div>`;

                // Wire character counters
                container.querySelectorAll('.soa-tpl-field').forEach(field => {
                    field.addEventListener('input', () => {
                        const counter = field.closest('.col-12, .col-md-6')?.querySelector('.soa-tpl-charcount');
                        if (counter) {
                            // @ts-ignore
                            const max = parseInt(counter.dataset.max) || 500;
                            // @ts-ignore
                            const len = field.value.length;
                            counter.textContent = `${len}/${max}`;
                            counter.classList.toggle('text-danger', len >= max);
                        }
                    });
                });

                // Wire save buttons
                container.querySelectorAll('.soa-tpl-save-btn').forEach(btn => {
                    // @ts-ignore
                    btn.addEventListener('click', () => this.saveSoaTemplate(btn.dataset.standing));
                });

                // Wire preview buttons
                container.querySelectorAll('.soa-tpl-preview-btn').forEach(btn => {
                    // @ts-ignore
                    btn.addEventListener('click', () => this.previewSoaTemplate(btn.dataset.standing));
                });

                // Wire delete buttons
                container.querySelectorAll('.soa-tpl-delete-btn').forEach(btn => {
                    // @ts-ignore
                    btn.addEventListener('click', () => this.deleteSoaTemplate(btn.dataset.standing));
                });
            };

App._collectSoaTplFields = function (standing) {
                // NOTE: intentionally NOT async — callers use the returned object
                // directly (no await). Making it async would hand api() a Promise,
                // which JSON.stringify() turns into "{}", dropping standing_type.
                const payload = { standing_type: standing };
                const fields = ['payment_note_line1', 'payment_note_line2', 'reminder_1', 'reminder_2', 'reminder_3', 'reminder_4', 'reminder_5', 'reminder_6'];
                for (const f of fields) {
                    const el = document.querySelector(`#soa-tpl-pane-${standing} [data-field="${f}"]`);
                    // @ts-ignore
                    payload[f] = el ? el.value.trim() : '';
                }
                return payload;
            };

App.saveSoaTemplate = async function (standing) {
                const btn = document.querySelector(`.soa-tpl-save-btn[data-standing="${standing}"]`);
                const status = document.querySelector(`.soa-tpl-save-status[data-standing="${standing}"]`);
                if (!btn) return;
                const payload = this._collectSoaTplFields(standing);

                // @ts-ignore
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving\u2026';
                try {
                    const result = await this.api('save_soa_template', payload);
                    if (result?.status === 'success') {
                        if (status) { status.textContent = '\u2714 Saved'; status.className = 'text-success small soa-tpl-save-status'; setTimeout(() => status.textContent = '', 3000); }
                        this.showToast('SOA template saved.', 'success');
                        // Refresh data to update override badges
                        this._soaTplLoaded = false;
                        await this.loadSoaTemplates();
                    }
                } catch (e) {
                    if (status) { status.textContent = '\u2716 ' + e.message; status.className = 'text-danger small soa-tpl-save-status'; }
                    this.showToast('Failed to save template: ' + e.message, 'danger');
                } finally {
                    // @ts-ignore
                    btn.disabled = false;
                    const label = standing === 'default' ? 'Default' : standing === 'delinquent' ? 'Delinquent Override' : 'On Terms Override';
                    btn.innerHTML = `<i class="bi bi-check-lg me-1"></i>Save ${label}`;
                }
            };

App.previewSoaTemplate = async function (standing) {
                const btn = document.querySelector(`.soa-tpl-preview-btn[data-standing="${standing}"]`);
                if (!btn) return;
                const payload = this._collectSoaTplFields(standing);

                // @ts-ignore
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating\u2026';
                try {
                    const response = await this.api('preview_soa_template', payload, 'POST', false);
                    if (response instanceof Response) {
                        const blob = await response.blob();
                        const url = URL.createObjectURL(blob);
                        window.open(url, '_blank', 'noopener');
                        setTimeout(() => URL.revokeObjectURL(url), 60000);
                    }
                } catch (e) {
                    this.showToast('Preview failed: ' + e.message, 'danger');
                } finally {
                    // @ts-ignore
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-eye me-1"></i>Preview PDF';
                }
            };

App.deleteSoaTemplate = async function (standing) {
                if (standing === 'default') return;
                const label = standing === 'delinquent' ? 'Delinquent' : 'On Terms';
                if (!await App.notify.confirm(`Remove the ${label} override? Properties with this standing will use the Default template instead.`)) return;

                try {
                    const result = await this.api('delete_soa_template', { standing_type: standing });
                    if (result?.status === 'success') {
                        this.showToast(`${label} override removed.`, 'success');
                        this._soaTplLoaded = false;
                        await this.loadSoaTemplates();
                    }
                } catch (e) {
                    this.showToast('Delete failed: ' + e.message, 'danger');
                }
            };

App.getRefDataMeta = function () {
                return {
                    payment_type:       { label: 'Payment Types', group: 'Financial', icon: 'receipt-cutoff', desc: 'Types of payments accepted (dues, bonds, etc.)', bound: 'Payment forms, filters, reports' },
                    payment_method:     { label: 'Payment Methods', group: 'Financial', icon: 'wallet2', desc: 'How payments are received', bound: 'Payment entry modal, edit form' },
                    expense_category:   { label: 'Expense Categories', group: 'Financial', icon: 'tags', desc: 'Expense classification tags', bound: 'Expense forms, filters, budget reports' },
                    bond_disposition:   { label: 'Bond Dispositions', group: 'Financial', icon: 'arrow-return-left', desc: 'Refund/forfeiture outcomes for bonds', bound: 'Refund processing, refund table' },
                    collection_method:  { label: 'Collection Methods', group: 'Financial', icon: 'cash-stack', desc: 'Methods used for collection follow-ups', bound: 'Collection tracking' },
                    property_status:    { label: 'Property Statuses', group: 'Community', icon: 'building', desc: 'Status values for properties', bound: 'Property forms, filters, dashboard counts' },
                    house_model:        { label: 'House Models', group: 'Community', icon: 'house-door', desc: 'Available house model types in the subdivision', bound: 'Property forms, property details' },
                    violation_status:   { label: 'Violation Statuses', group: 'Community', icon: 'exclamation-triangle', desc: 'Status tracking for violations', bound: 'Violation forms, filters, badges' },
                    violation_type:     { label: 'Violation Types', group: 'Community', icon: 'exclamation-octagon', desc: 'Categories of violations', bound: 'Violation forms' },
                    tenant_relationship:{ label: 'Tenant Relationships', group: 'Community', icon: 'people', desc: 'Relationship of tenant to owner', bound: 'Tenant registration forms' },
                    user_role:          { label: 'User Roles', group: 'Administration', icon: 'person-badge', desc: 'System access roles', bound: 'User management forms' },
                    user_status:        { label: 'User Statuses', group: 'Administration', icon: 'person-check', desc: 'Account status values', bound: 'User management badges' },
                    announcement_priority: { label: 'Announcement Priorities', group: 'Communications', icon: 'flag', desc: 'Priority levels for announcements', bound: 'Announcement forms, badges' },
                    announcement_category: { label: 'Announcement Categories', group: 'Communications', icon: 'tag', desc: 'Topic categories for announcements', bound: 'Announcement forms, filters' },
                    event_category:     { label: 'Event Categories', group: 'Communications', icon: 'calendar-event', desc: 'Types of community events', bound: 'Event forms, event cards' },
                    event_recurrence:   { label: 'Event Recurrence', group: 'Communications', icon: 'arrow-repeat', desc: 'Recurring event frequency options', bound: 'Event scheduling forms' },
                    booking_amenity:    { label: 'Booking Amenities', group: 'Assets', icon: 'geo-alt', desc: 'Bookable facilities/amenities', bound: 'Booking page facility toggle' },
                    booking_status:     { label: 'Booking Statuses', group: 'Assets', icon: 'calendar-check', desc: 'Status values for bookings', bound: 'Booking filters, badges' },
                    booking_recurring:  { label: 'Booking Recurrence', group: 'Assets', icon: 'arrow-repeat', desc: 'Repeat patterns for bookings', bound: 'Booking modal recurring section' },
                    inventory_status:   { label: 'Inventory Statuses', group: 'Assets', icon: 'box-seam', desc: 'Status tracking for inventory items', bound: 'Inventory forms, badges' },
                    maintenance_status: { label: 'Maintenance Statuses', group: 'Assets', icon: 'tools', desc: 'Status tracking for maintenance requests', bound: 'Maintenance filters, badges' },
                    maintenance_priority: { label: 'Maintenance Priorities', group: 'Assets', icon: 'speedometer2', desc: 'Priority levels for maintenance', bound: 'Maintenance forms, filters' },
                    maintenance_category: { label: 'Maintenance Categories', group: 'Assets', icon: 'wrench-adjustable', desc: 'Types of maintenance work', bound: 'Maintenance forms' },
                    audit_finding_severity: { label: 'Audit Finding Severity', group: 'Administration', icon: 'shield-check', desc: 'Severity levels for audit findings', bound: 'Audit center' },
                    audit_report_type:  { label: 'Audit Report Types', group: 'Administration', icon: 'file-earmark-check', desc: 'Types of audit reports', bound: 'Audit center' },
                    fine_status:        { label: 'Fine Statuses', group: 'Financial', icon: 'currency-dollar', desc: 'Payment status for violation fines', bound: 'Violation fine tracking' },
                    fine_type:          { label: 'Fine Types', group: 'Financial', icon: 'cash', desc: 'Categories of fines', bound: 'Violation fine forms' },
                    report_type:        { label: 'Report Types', group: 'Administration', icon: 'file-earmark-bar-graph', desc: 'Types of generated reports', bound: 'Report generation' },
                };
            };

App.loadReferenceData = async function () {
                const container = document.getElementById('refdata-container');
                if (!container) return;
                container.innerHTML = '<div class="text-center py-5"><span class="spinner-border"></span><p class="mt-2 text-muted">Loading reference data...</p></div>';
                const result = await this.api('get_reference_data_summary');
                if (!result?.data) { container.innerHTML = '<div class="alert alert-danger">Failed to load reference data.</div>'; return; }
                this._refData = result.data;
                this._refDataLoaded = true;
                this._refDataBondTypes = result.bond_types || [];
                this._refDataHouseModelsInUse = result.house_models_in_use || [];
                this.renderReferenceDataUI();
            };

App.renderReferenceDataUI = function () {
                const container = document.getElementById('refdata-container');
                if (!container) return;
                const meta = this.getRefDataMeta();
                const data = this._refData || {};
                const allCats = [...new Set([...Object.keys(meta), ...Object.keys(data)])];
                const groups = {};
                allCats.forEach(cat => {
                    const m = meta[cat] || { label: cat.replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()), group: 'Other', icon: 'tag', desc: '', bound: '' };
                    if (!groups[m.group]) groups[m.group] = [];
                    groups[m.group].push({ cat, meta: m, values: data[cat] || [] });
                });
                const groupOrder = ['Financial', 'Community', 'Communications', 'Assets', 'Administration', 'Other'];
                const groupIcons = { Financial: 'currency-dollar', Community: 'houses', Communications: 'megaphone', Assets: 'box-seam', Administration: 'gear', Other: 'three-dots' };

                container.innerHTML = groupOrder.filter(g => groups[g]?.length).map(g => {
                    const items = groups[g];
                    return `<div class="refdata-group mb-4" data-group="${g}">
                        <h6 class="text-uppercase text-muted fw-bold small mb-2"><i class="bi bi-${groupIcons[g] || 'tag'} me-1"></i>${g} <span class="badge bg-secondary rounded-pill ms-1">${items.length}</span></h6>
                        <div class="row g-2">${items.map(item => {
                            const activeCount = item.values.filter(v => Number(v.is_active) === 1).length;
                            const totalCount = item.values.length;
                            return `<div class="col-lg-6 refdata-item" data-cat="${item.cat}" data-label="${item.meta.label.toLowerCase()}">
                                <div class="card border-0 shadow-sm">
                                    <div class="card-header py-2 d-flex align-items-center justify-content-between bg-white border-bottom" style="cursor:pointer" onclick="App.toggleRefDataCard('${item.cat}')">
                                        <div class="d-flex align-items-center gap-2">
                                            <i class="bi bi-${item.meta.icon} text-primary"></i>
                                            <strong class="small">${item.meta.label}</strong>
                                            <span class="badge bg-primary bg-opacity-10 text-primary small">${activeCount} active</span>
                                            ${totalCount > activeCount ? `<span class="badge bg-secondary bg-opacity-10 text-secondary small">${totalCount - activeCount} inactive</span>` : ''}
                                        </div>
                                        <i class="bi bi-chevron-down refdata-chevron-${item.cat} transition-transform"></i>
                                    </div>
                                    <div class="collapse" id="refdata-body-${item.cat}">
                                        <div class="card-body p-2">
                                            <p class="text-muted small mb-1">${item.meta.desc}</p>
                                            <p class="small mb-2"><i class="bi bi-link-45deg me-1 text-info"></i><strong>Used in:</strong> ${item.meta.bound || 'N/A'}</p>
                                            <div class="table-responsive">
                                                <table class="table table-sm table-hover mb-0 small">
                                                    <thead><tr><th scope="col">Key</th><th scope="col">Label</th><th scope="col">Color</th><th scope="col">Active</th><th scope="col">Default</th><th scope="col" width="80"></th></tr></thead>
                                                    <tbody>${item.values.map(v => `<tr class="${Number(v.is_active) === 0 ? 'text-decoration-line-through opacity-50' : ''}">
                                                        <td><code class="small">${this.sanitizeHTML(v.lookup_key)}</code></td>
                                                        <td>${this.sanitizeHTML(v.label)}</td>
                                                        <td>${v.badge_color ? `<span class="badge bg-${v.badge_color}">${v.badge_color}</span>` : '<span class="text-muted">\u2014</span>'}</td>
                                                        <td>${Number(v.is_active) === 1 ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-danger"></i>'}</td>
                                                        <td>${Number(v.is_default) === 1 ? '<i class="bi bi-star-fill text-warning"></i>' : ''}</td>
                                                        <td class="text-end">${this.user.role === 'superadmin' ? `<button class="btn btn-outline-primary btn-sm py-0 px-1" onclick="App.showEditLookupModal(${v.id}, '${item.cat}')" title="Edit"><i class="bi bi-pencil"></i></button> <button class="btn btn-outline-danger btn-sm py-0 px-1" onclick="App.deleteLookupValue(${v.id}, '${item.cat}')" title="Deactivate"><i class="bi bi-trash"></i></button>` : ''}</td>
                                                    </tr>`).join('') || '<tr><td colspan="6" class="text-center text-muted py-2">No values defined</td></tr>'}</tbody>
                                                </table>
                                            </div>
                                            ${this.user.role === 'superadmin' ? `<button class="btn btn-sm btn-outline-primary mt-2" onclick="App.showAddLookupModal('${item.cat}')"><i class="bi bi-plus-circle me-1"></i>Add Value</button>` : ''}
                                        </div>
                                    </div>
                                </div>
                            </div>`;
                        }).join('')}</div>
                    </div>`;
                }).join('');
            };

App.toggleRefDataCard = function (cat) {
                const body = document.getElementById(`refdata-body-${cat}`);
                if (!body) return;
                const chevron = document.querySelector(`.refdata-chevron-${cat}`);
                if (body.classList.contains('show')) {
                    body.classList.remove('show');
                    // @ts-ignore
                    if (chevron) chevron.style.transform = '';
                } else {
                    body.classList.add('show');
                    // @ts-ignore
                    if (chevron) chevron.style.transform = 'rotate(180deg)';
                }
            };

App.filterReferenceData = function (query) {
                const q = query.toLowerCase().trim();
                document.querySelectorAll('.refdata-item').forEach(el => {
                    // @ts-ignore
                    const cat = el.dataset.cat || '';
                    // @ts-ignore
                    const label = el.dataset.label || '';
                    // @ts-ignore
                    el.style.display = (!q || cat.includes(q) || label.includes(q)) ? '' : 'none';
                });
                document.querySelectorAll('.refdata-group').forEach(g => {
                    const visible = g.querySelectorAll('.refdata-item[style=""], .refdata-item:not([style])');
                    // @ts-ignore
                    g.style.display = visible.length ? '' : 'none';
                });
            };

App.showAddLookupModal = function (category) {
                const meta = this.getRefDataMeta()[category] || {};
                this.renderModal({
                    id: 'add-lookup-modal', title: `Add Value: ${meta.label || category}`, size: 'md',
                    body: `<form id="add-lookup-form">
                        <input type="hidden" name="category" value="${category}">
                        <div class="mb-3"><label class="form-label">Key <small class="text-muted">(lowercase, underscores)</small></label><input type="text" class="form-control" name="lookup_key" required pattern="[a-z0-9_]+" title="Lowercase letters, numbers, underscores only"></div>
                        <div class="mb-3"><label class="form-label">Display Label</label><input type="text" class="form-control" name="label" required></div>
                        <div class="row g-3">
                            <div class="col-md-4"><label class="form-label">Badge Color</label><select class="form-select" name="badge_color"><option value="">None</option><option value="primary">Primary</option><option value="secondary">Secondary</option><option value="success">Success</option><option value="danger">Danger</option><option value="warning">Warning</option><option value="info">Info</option><option value="dark">Dark</option></select></div>
                            <div class="col-md-4"><label class="form-label">Sort Order</label><input type="number" class="form-control" name="sort_order" value="0"></div>
                            <div class="col-md-4 d-flex align-items-end gap-3">
                                <div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" checked id="lv-active"><label class="form-check-label" for="lv-active">Active</label></div>
                                <div class="form-check"><input class="form-check-input" type="checkbox" name="is_default" id="lv-default"><label class="form-check-label" for="lv-default">Default</label></div>
                            </div>
                        </div>
                    </form>`,
                    footer: `<button class="btn btn-primary" id="save-new-lookup-btn"><i class="bi bi-check-lg me-1"></i>Save</button>`
                });
                document.getElementById('save-new-lookup-btn')?.addEventListener('click', async () => {
                    const form = document.getElementById('add-lookup-form');
                    // @ts-ignore
                    if (!form.checkValidity()) { form.reportValidity(); return; }
                    // @ts-ignore
                    const fd = new FormData(form);
                    // @ts-ignore
                    const payload = { category: fd.get('category'), lookup_key: fd.get('lookup_key'), label: fd.get('label'), badge_color: fd.get('badge_color') || null, sort_order: parseInt(fd.get('sort_order')) || 0, is_active: form.querySelector('[name=is_active]').checked ? 1 : 0, is_default: form.querySelector('[name=is_default]').checked ? 1 : 0 };
                    const r = await this.api('save_lookup_value', payload, 'POST');
                    if (r?.status === 'success') {
                        bootstrap.Modal.getInstance(document.getElementById('add-lookup-modal'))?.hide();
                        this.showToast('Value added successfully.', 'success');
                        this.loadReferenceData();
                        await this.loadLookups();
                    }
                });
            };

App.showEditLookupModal = function (id, category) {
                const values = this._refData?.[category] || [];
                const item = values.find(v => String(v.id) === String(id));
                if (!item) return;
                const meta = this.getRefDataMeta()[category] || {};
                this.renderModal({
                    id: 'edit-lookup-modal', title: `Edit: ${meta.label || category}`, size: 'md',
                    body: `<form id="edit-lookup-form">
                        <input type="hidden" name="id" value="${item.id}">
                        <input type="hidden" name="category" value="${category}">
                        <div class="mb-3"><label class="form-label">Key</label><input type="text" class="form-control" name="lookup_key" value="${this.sanitizeHTML(item.lookup_key)}" required pattern="[a-z0-9_A-Z ]+" ></div>
                        <div class="mb-3"><label class="form-label">Display Label</label><input type="text" class="form-control" name="label" value="${this.sanitizeHTML(item.label)}" required></div>
                        <div class="row g-3">
                            <div class="col-md-4"><label class="form-label">Badge Color</label><select class="form-select" name="badge_color"><option value="">None</option>${['primary','secondary','success','danger','warning','info','dark'].map(c => `<option value="${c}" ${item.badge_color === c ? 'selected' : ''}>${c}</option>`).join('')}</select></div>
                            <div class="col-md-4"><label class="form-label">Icon</label><input type="text" class="form-control" name="icon" value="${this.sanitizeHTML(item.icon || '')}" placeholder="bi icon name"></div>
                            <div class="col-md-4"><label class="form-label">Sort Order</label><input type="number" class="form-control" name="sort_order" value="${item.sort_order || 0}"></div>
                        </div>
                        <div class="mt-3 d-flex gap-3">
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="is_active" ${Number(item.is_active) === 1 ? 'checked' : ''} id="elv-active"><label class="form-check-label" for="elv-active">Active</label></div>
                            <div class="form-check"><input class="form-check-input" type="checkbox" name="is_default" ${Number(item.is_default) === 1 ? 'checked' : ''} id="elv-default"><label class="form-check-label" for="elv-default">Default</label></div>
                        </div>
                    </form>`,
                    footer: `<button class="btn btn-primary" id="save-edit-lookup-btn"><i class="bi bi-check-lg me-1"></i>Save Changes</button>`
                });
                document.getElementById('save-edit-lookup-btn')?.addEventListener('click', async () => {
                    const form = document.getElementById('edit-lookup-form');
                    // @ts-ignore
                    if (!form.checkValidity()) { form.reportValidity(); return; }
                    // @ts-ignore
                    const fd = new FormData(form);
                    // @ts-ignore
                    const payload = { id: parseInt(fd.get('id')), category: fd.get('category'), lookup_key: fd.get('lookup_key'), label: fd.get('label'), badge_color: fd.get('badge_color') || null, icon: fd.get('icon') || null, sort_order: parseInt(fd.get('sort_order')) || 0, is_active: form.querySelector('[name=is_active]').checked ? 1 : 0, is_default: form.querySelector('[name=is_default]').checked ? 1 : 0 };
                    const r = await this.api('save_lookup_value', payload, 'POST');
                    if (r?.status === 'success') {
                        bootstrap.Modal.getInstance(document.getElementById('edit-lookup-modal'))?.hide();
                        this.showToast('Value updated.', 'success');
                        this.loadReferenceData();
                        await this.loadLookups();
                    }
                });
            };

App.deleteLookupValue = async function (id, category) {
                if (!await App.notify.confirm('Deactivate this value? It will no longer appear in dropdowns but existing records are preserved.')) return;
                const r = await this.api('delete_lookup_value', { id }, 'POST');
                if (r?.status === 'success') {
                    this.showToast('Value deactivated.', 'success');
                    this.loadReferenceData();
                    await this.loadLookups();
                }
            };

App.showAddCategoryModal = function () {
                this.renderModal({
                    id: 'add-category-modal', title: 'Create New Lookup Category', size: 'md',
                    body: `<form id="add-category-form">
                        <div class="mb-3"><label class="form-label">Category Key <small class="text-muted">(lowercase_with_underscores)</small></label><input type="text" class="form-control" name="category" required pattern="[a-z_]+" title="Lowercase letters and underscores only"></div>
                        <div class="mb-3"><label class="form-label">Initial Value Key</label><input type="text" class="form-control" name="lookup_key" required></div>
                        <div class="mb-3"><label class="form-label">Initial Value Label</label><input type="text" class="form-control" name="label" required></div>
                    </form>`,
                    footer: `<button class="btn btn-primary" id="save-new-category-btn"><i class="bi bi-check-lg me-1"></i>Create</button>`
                });
                document.getElementById('save-new-category-btn')?.addEventListener('click', async () => {
                    const form = document.getElementById('add-category-form');
                    // @ts-ignore
                    if (!form.checkValidity()) { form.reportValidity(); return; }
                    // @ts-ignore
                    const fd = new FormData(form);
                    const r = await this.api('save_lookup_value', { category: fd.get('category'), lookup_key: fd.get('lookup_key'), label: fd.get('label'), sort_order: 1, is_active: 1 }, 'POST');
                    if (r?.status === 'success') {
                        bootstrap.Modal.getInstance(document.getElementById('add-category-modal'))?.hide();
                        this.showToast('Category created.', 'success');
                        this.loadReferenceData();
                        await this.loadLookups();
                    }
                });
            };
