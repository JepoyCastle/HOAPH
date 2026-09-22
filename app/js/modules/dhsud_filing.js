/**
 * DHSUD Filing — cadence calendar, officer e-sign, draft vs gated send.
 */
App.dhsudFilingState = {
    packet: null,
    history: [],
    compliance: null,
    sigPad: null,
};

App.renderDhsudFilingPage = async function (container) {
    if (!this.hasAccess('dhsud_filing')) return this.renderAccessDenied(container);
    if (!this.isModuleEnabled('dhsud_filing')) return this.renderModuleDisabled(container, 'dhsud_filing');

    const year = new Date().getFullYear();
    const s = this.settings || {};
    const [histRes, compRes] = await Promise.all([
        this.api('dhsud_list_filings', {}, 'GET', false),
        this.api('dhsud_compliance', { fiscal_year: year }, 'GET', false),
    ]);
    this.dhsudFilingState.history = histRes?.data || [];
    this.dhsudFilingState.compliance = compRes?.data || null;

    const autoOn = (s.dhsud_auto_send_enabled === '1') || compRes?.data?.auto_send_enabled;
    const electionDate = s.dhsud_election_date || compRes?.data?.election_date || '';

    container.innerHTML = `
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
        <div>
            <h1 class="h3 mb-1"><i class="bi bi-building-check me-2"></i>DHSUD Filing</h1>
            <p class="text-muted mb-0">The system detects yearly vs election vs keep-current work, generates the files, fills recipients, and attaches matching Documents uploads.</p>
        </div>
    </div>

    <div class="alert alert-info d-flex align-items-start">
        <i class="bi bi-calendar3 fs-4 me-3"></i>
        <div>
            <strong>DHSUD is not monthly.</strong> RA 9904 / 2021 IRR: yearly reports within 90 days after fiscal year-end, and election reports within 15 days after an election.
            The resident master file is kept current here; that is internal, not a monthly submission.
        </div>
    </div>

    <div id="dhsud-calendar">${this.dhsudCalendarHtml(this.dhsudFilingState.compliance)}</div>

    <div class="row g-3 mt-1">
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header fw-semibold">Prepare a packet</div>
                <div class="card-body">
                    <label class="form-label">What to prepare</label>
                    <select id="dhsud-packet-type" class="form-select mb-3">
                        <option value="inquiry">Inquiry — how to submit + draft master list</option>
                        <option value="masterlist">Master list of members only</option>
                        <option value="annual">Annual reportorial packet</option>
                        <option value="election">Election report packet</option>
                    </select>
                    <label class="form-label">Fiscal year</label>
                    <input type="number" id="dhsud-year" class="form-control mb-3" value="${year}" min="2020" max="2100">
                    <button class="btn btn-primary w-100" type="button" onclick="App.dhsudPreparePacket()">
                        <i class="bi bi-files me-1"></i> Generate packet for review
                    </button>
                    <p class="small text-muted mt-2 mb-0">Uses current homeowners, lots, officers, and matching files from Documents. Generating a new packet resets officer e-signs for that packet.</p>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card h-100">
                <div class="card-header fw-semibold">Recipients and filing rules</div>
                <div class="card-body">
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label">To (DHSUD)</label>
                            <input type="email" class="form-control" id="dhsud-set-to" value="${this.sanitizeHTML(s.dhsud_to_email || '')}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">CC (optional)</label>
                            <input type="email" class="form-control" id="dhsud-set-cc" value="${this.sanitizeHTML(s.dhsud_cc_email || '')}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Secretary name</label>
                            <input type="text" class="form-control" id="dhsud-set-sec" value="${this.sanitizeHTML(s.dhsud_secretary_name || '')}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">President name (attestor)</label>
                            <input type="text" class="form-control" id="dhsud-set-pres" value="${this.sanitizeHTML(s.dhsud_president_name || '')}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">DHSUD / HLURB registration no.</label>
                            <input type="text" class="form-control" id="dhsud-set-reg" value="${this.sanitizeHTML(s.dhsud_registration_number || '')}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Last election date</label>
                            <input type="date" class="form-control" id="dhsud-set-election" value="${this.sanitizeHTML(electionDate)}">
                        </div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="dhsud-set-autosend" ${autoOn ? 'checked' : ''}>
                                <label class="form-check-label" for="dhsud-set-autosend">Auto-send the certified master list after secretary + president e-sign</label>
                            </div>
                            <p class="small text-muted mb-0">Off by default. Annual GIS and election minutes stay as mailbox drafts until you notarize them — those never auto-send.</p>
                        </div>
                    </div>
                    <button class="btn btn-outline-secondary btn-sm mt-3" type="button" onclick="App.dhsudSaveSettings()">
                        <i class="bi bi-save me-1"></i> Save destination
                    </button>
                    <p class="small text-muted mt-2 mb-0">Destination email: <code></code>. Set your DHSUD regional office email and address in the fields above.</p>
                </div>
            </div>
        </div>
    </div>

    <div id="dhsud-packet-panel" class="mt-3"></div>

    <div class="card mt-3">
        <div class="card-header fw-semibold">Recent filings</div>
        <div class="card-body p-0">
            ${this.dhsudHistoryTable(this.dhsudFilingState.history)}
        </div>
    </div>
    `;
};

App.dhsudCalendarHtml = function (data) {
    if (!data?.items) {
        return '<p class="text-muted">Could not load the compliance calendar.</p>';
    }
    const esc = (v) => this.sanitizeHTML(v ?? '');
    const cards = data.items.map(item => {
        const due = item.due || {};
        const state = due.state || '';
        const badge = {
            due: '<span class="badge bg-warning text-dark">Due now</span>',
            overdue: '<span class="badge bg-danger">Overdue</span>',
            upcoming: '<span class="badge bg-secondary">Upcoming</span>',
            ongoing: '<span class="badge bg-info text-dark">Internal</span>',
            set_election_date: '<span class="badge bg-light text-dark">Set election date</span>',
        }[state] || `<span class="badge bg-light text-dark">${esc(state)}</span>`;
        const notary = item.requires_notary
            ? `<div class="small text-danger mt-1"><i class="bi bi-pen me-1"></i>Needs notarization: ${esc((item.notary_items || []).join('; '))}. Draft only until you notarize.</div>`
            : (item.auto_send_ok
                ? '<div class="small text-success mt-1"><i class="bi bi-check2-circle me-1"></i>Not notarized in the IRR. Secretary certifies, president attests, then it may auto-send.</div>'
                : '<div class="small text-muted mt-1">Not filed with DHSUD on a monthly cadence.</div>');
        const missing = (item.missing_uploads || []).map(m => `<li>${esc(m)}</li>`).join('');
        const found = (item.found_uploads || []).map(f => {
            const title = f.document?.title || f.document?.original_filename || f.label;
            return `<li>${esc(f.label)}: ${esc(title)}</li>`;
        }).join('');
        const signed = Object.keys(item.signatures?.signed || {});
        const missingSig = item.signatures?.missing || [];
        const sigLine = item.signers?.length
            ? `<div class="small mt-1">E-sign: ${esc(signed.join(', ') || 'none yet')} ${missingSig.length ? ' - waiting on ' + esc(missingSig.join(', ')) : ''}</div>`
            : '';
        const prepare = item.packet_type
            ? `<button type="button" class="btn btn-sm btn-outline-primary mt-2" onclick="App.dhsudPrepareFromCalendar('${esc(item.packet_type)}')">Generate this packet</button>`
            : `<a class="btn btn-sm btn-outline-secondary mt-2" href="#documents">Upload in Documents</a>`;
        return `<div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between gap-2"><div class="fw-semibold">${esc(item.label)}</div>${badge}</div>
                    <div class="small text-muted mt-1">${esc(item.cadence_label)}</div>
                    ${due.due_on ? `<div class="small mt-1">Due ${esc(due.due_on)}</div>` : ''}
                    ${notary}
                    ${found ? `<ul class="small mb-0 mt-2">${found}</ul>` : ''}
                    ${missing ? `<div class="small text-warning mt-1">Missing uploads:</div><ul class="small mb-0">${missing}</ul>` : ''}
                    ${sigLine}
                    ${prepare}
                </div>
            </div>
        </div>`;
    }).join('');
    return `<div class="row g-3 mb-3">${cards}</div>
        <p class="small text-muted">Upload the latest General Assembly minutes, election reports, and board resolutions in <a href="#documents">Documents</a> (categories: GA Minutes, Election Report, Resolution, Financial). Matching files are attached automatically.</p>`;
};

App.dhsudPrepareFromCalendar = function (packetType) {
    const sel = document.getElementById('dhsud-packet-type');
    if (sel) sel.value = packetType;
    this.dhsudPreparePacket();
};

App.dhsudHistoryTable = function (rows) {
    if (!rows.length) {
        return '<p class="text-muted p-3 mb-0">No drafts or filings yet.</p>';
    }
    const body = rows.map(r => {
        const atts = Array.isArray(r.attachments) ? r.attachments.join(', ') : '';
        let badge = '<span class="badge bg-secondary">.eml file</span>';
        if (r.status === 'draft_saved') badge = '<span class="badge bg-success">Mailbox draft</span>';
        if (r.status === 'sent') badge = '<span class="badge bg-primary">Sent</span>';
        return `<tr>
            <td>${this.sanitizeHTML(r.created_at || '')}</td>
            <td>${this.sanitizeHTML(r.packet_type || '')}</td>
            <td>${this.sanitizeHTML(r.to_email || '')}</td>
            <td>${this.sanitizeHTML(r.subject || '')}</td>
            <td>${badge} ${r.mailbox_folder ? this.sanitizeHTML(r.mailbox_folder) : ''}</td>
            <td class="small">${this.sanitizeHTML(atts)}</td>
        </tr>`;
    }).join('');
    return `<div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>When</th><th>Packet</th><th>To</th><th>Subject</th><th>Where</th><th>Files</th></tr></thead>
        <tbody>${body}</tbody>
    </table></div>`;
};

App.dhsudSaveSettings = async function () {
    const payload = {
        dhsud_to_email: document.getElementById('dhsud-set-to')?.value.trim() || '',
        dhsud_cc_email: document.getElementById('dhsud-set-cc')?.value.trim() || '',
        dhsud_secretary_name: document.getElementById('dhsud-set-sec')?.value.trim() || '',
        dhsud_president_name: document.getElementById('dhsud-set-pres')?.value.trim() || '',
        dhsud_registration_number: document.getElementById('dhsud-set-reg')?.value.trim() || '',
        dhsud_election_date: document.getElementById('dhsud-set-election')?.value.trim() || '',
        dhsud_auto_send_enabled: document.getElementById('dhsud-set-autosend')?.checked ? '1' : '0',
    };
    const res = await this.api('dhsud_save_settings', payload);
    if (res && res.status === 'success') {
        Object.assign(this.settings, payload);
        this.showToast('DHSUD destination saved.', 'success');
        const year = parseInt(document.getElementById('dhsud-year')?.value || String(new Date().getFullYear()), 10);
        const comp = await this.api('dhsud_compliance', { fiscal_year: year }, 'GET', false);
        this.dhsudFilingState.compliance = comp?.data || null;
        const cal = document.getElementById('dhsud-calendar');
        if (cal) cal.innerHTML = this.dhsudCalendarHtml(this.dhsudFilingState.compliance);
    }
};

App.dhsudPreparePacket = async function () {
    const packet_type = document.getElementById('dhsud-packet-type')?.value || 'inquiry';
    const fiscal_year = parseInt(document.getElementById('dhsud-year')?.value || String(new Date().getFullYear()), 10);
    const res = await this.api('dhsud_preview_packet', { packet_type, fiscal_year });
    if (!res || res.status !== 'success') return;
    this.dhsudFilingState.packet = res.data;
    this.dhsudRenderPacket(res.data);
};

App.dhsudFileUrl = function (token, file, inline) {
    return `${this.apiBaseUrl}?action=dhsud_download_file&token=${encodeURIComponent(token)}&file=${encodeURIComponent(file)}${inline ? '&inline=1' : ''}`;
};

App.dhsudPrintUrl = function (token, kind, autoPrint) {
    return `${this.apiBaseUrl}?action=dhsud_print_report&token=${encodeURIComponent(token)}&kind=${encodeURIComponent(kind)}${autoPrint ? '&print=1' : ''}`;
};

App.dhsudRenderPacket = function (data) {
    const panel = document.getElementById('dhsud-packet-panel');
    if (!panel) return;
    const esc = (v) => this.sanitizeHTML(v ?? '');
    const rules = data.rules || {};
    const files = (data.files || []).map((f) => {
        const url = this.dhsudFileUrl(data.token, f.filename);
        const viewUrl = this.dhsudFileUrl(data.token, f.filename, true);
        const kind = f.print_kind || '';
        const printUrl = kind ? this.dhsudPrintUrl(data.token, kind, true) : '';
        const kb = Math.max(1, Math.round((f.bytes || 0) / 1024));
        const notaryBadge = f.requires_notary
            ? '<span class="badge bg-warning text-dark ms-1">Print + notarize</span>'
            : (kind === 'masterlist' ? '<span class="badge bg-success ms-1">E-sign only</span>' : '');
        return `<label class="list-group-item">
            <div class="d-flex align-items-start gap-2">
                <input class="form-check-input mt-1" type="checkbox" checked data-dhsud-file="${esc(f.filename)}">
                <div class="flex-grow-1">
                    <div class="fw-semibold">${esc(f.label)} ${notaryBadge}</div>
                    <div class="small text-muted">${esc(f.filename)} - ${kb} KB</div>
                    <div class="btn-group btn-group-sm mt-1">
                        <a class="btn btn-outline-primary" href="${viewUrl}" target="_blank" rel="noopener">View</a>
                        <a class="btn btn-outline-secondary" href="${url}" target="_blank" rel="noopener">Download</a>
                        ${printUrl ? `<a class="btn btn-outline-dark" href="${printUrl}" target="_blank" rel="noopener">Print</a>` : ''}
                    </div>
                </div>
            </div>
        </label>`;
    }).join('');

    const suggested = new Set((data.suggested_document_ids || []).map(Number));
    const docs = (data.documents || []).map(d => `
        <option value="${d.id}" ${suggested.has(Number(d.id)) ? 'selected' : ''}>${esc(d.title || d.original_filename || ('Document #' + d.id))}</option>
    `).join('');

    const officers = (data.officers || []).map(o =>
        `<tr><td>${esc(o.position)}</td><td>${esc(o.name)}</td><td>${esc(o.email)}</td></tr>`
    ).join('') || '<tr><td colspan="3" class="text-muted">No officer accounts found.</td></tr>';

    const preview = (data.members_preview || []).map(r =>
        `<tr>
            <td>${r.no}</td>
            <td>${esc(r.block)}</td>
            <td>${esc(r.lot)}</td>
            <td>${esc(r.member_name)}</td>
            <td>${esc(r.standing)}</td>
            <td>${esc(r.occupants)}</td>
        </tr>`
    ).join('');

    const c = data.counts || {};
    const imapNote = data.settings?.imap_ready
        ? 'Mailbox IMAP looks configured from your SMTP account. Draft will try Drafts folder first.'
        : 'IMAP is not configured. You will get an .eml file to open as a draft in Gmail/Outlook.';

    const notaryAlert = rules.requires_notary
        ? `<div class="alert alert-warning"><strong>Notarize before sending.</strong> ${(rules.notary_items || []).join('; ')}. Officer e-sign is the HOA certification; it does not replace a notary. This packet is saved as a mailbox draft only.</div>`
        : (rules.auto_send_ok
            ? `<div class="alert alert-success"><strong>No notarization in the IRR for the master list.</strong> Secretary certifies and president attests with e-sign. After both signs, you can send — or enable auto-send in the settings above.</div>`
            : `<div class="alert alert-secondary">Inquiry / ad hoc. Recipients are filled; save a draft, recheck attachments, then send from your mailbox.</div>`);

    const missingSig = data.signatures?.missing || [];
    const signed = data.signatures?.signed || {};
    const required = data.signatures?.required || rules.signers || [];
    const myRole = this.user?.role || '';
    const canSignAsOfficer = required.includes(myRole);
    const canSignAsAdmin = ['superadmin', 'admin'].includes(myRole) && required.length > 0;
    const iMustSign = (canSignAsOfficer && !signed[myRole]) || (canSignAsAdmin && missingSig.length > 0);
    const already = signed[myRole]
        ? `<div class="small text-success mb-2">You already e-signed as ${esc(myRole)} on ${esc(signed[myRole].signed_at || '')}.</div>`
        : '';
    const sigList = required.length
        ? `<ul class="small mb-2">${required.map(r => {
            const row = signed[r];
            return row
                ? `<li>${esc(r)}: signed by ${esc(row.signer_name)} (${esc(row.signed_at)})</li>`
                : `<li>${esc(r)}: waiting</li>`;
        }).join('')}</ul>`
        : '<p class="small text-muted">No officer e-sign required on this packet.</p>';
    const signAsOptions = (canSignAsAdmin ? missingSig : []).map(r =>
        `<option value="${esc(r)}">${esc(r)}</option>`
    ).join('');
    const signAsSelect = canSignAsAdmin && missingSig.length
        ? `<label class="form-label">Sign as</label>
           <select id="dhsud-sign-as" class="form-select form-select-sm mb-2">${signAsOptions}</select>
           <p class="small text-muted">Board logins here are admin/superadmin. Choose Secretary, President, or Treasurer for this signature.</p>`
        : '';
    const sigPad = iMustSign ? `
        ${signAsSelect}
        <label class="form-label">Draw your signature</label>
        <canvas id="dhsud-sig-pad" class="border rounded bg-white w-100" width="480" height="160" style="touch-action:none"></canvas>
        <div class="d-flex gap-2 mt-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="App.dhsudSigPad?.clear()">Clear</button>
            <button type="button" class="btn btn-sm btn-primary" onclick="App.dhsudSignPacket()">Save e-signature</button>
        </div>
    ` : (required.includes(myRole) ? already : (required.length && !canSignAsAdmin
        ? `<p class="small text-muted">Sign in as ${esc(missingSig.join(' or ') || 'the required officer')} to e-sign this packet.</p>`
        : ''));
    const canSend = rules.auto_send_ok && !rules.requires_notary && missingSig.length === 0;
    const sendBtn = canSend
        ? `<button type="button" class="btn btn-primary" onclick="App.dhsudSendOrDraft(false)">
                <i class="bi bi-send me-1"></i> Send to DHSUD now
           </button>`
        : (rules.requires_notary
            ? `<button type="button" class="btn btn-primary" disabled title="Notarize first, then send from your mailbox draft">
                    <i class="bi bi-send me-1"></i> Send blocked until notarized
               </button>`
            : '');
    const notaryPrintBtn = rules.requires_notary
        ? `<a class="btn btn-warning" href="${this.dhsudPrintUrl(data.token, 'notary_pack', true)}" target="_blank" rel="noopener">
                <i class="bi bi-printer me-1"></i> Print notary set
           </a>`
        : '';

    panel.innerHTML = `
    <div class="card border-primary">
        <div class="card-header bg-primary text-white fw-semibold">Review files, e-sign, then draft or send</div>
        <div class="card-body">
            ${notaryAlert}
            <p class="small text-muted">${esc(rules.cadence_label || '')}</p>
            <div class="row g-3 mb-3">
                <div class="col-md-3"><div class="border rounded p-2"><div class="small text-muted">Lots</div><div class="fs-4">${c.lots || 0}</div></div></div>
                <div class="col-md-3"><div class="border rounded p-2"><div class="small text-muted">Named members</div><div class="fs-4">${c.members || 0}</div></div></div>
                <div class="col-md-3"><div class="border rounded p-2"><div class="small text-muted">Good standing</div><div class="fs-4">${c.good_standing || 0}</div></div></div>
                <div class="col-md-3"><div class="border rounded p-2"><div class="small text-muted">Delinquent</div><div class="fs-4">${c.delinquent || 0}</div></div></div>
            </div>

            <div class="row g-3">
                <div class="col-lg-6">
                    <label class="form-label">To</label>
                    <input id="dhsud-to" type="email" class="form-control" value="${esc(data.settings?.to || '')}">
                    <label class="form-label mt-2">CC</label>
                    <input id="dhsud-cc" type="email" class="form-control" value="${esc(data.settings?.cc || '')}">
                    <label class="form-label mt-2">Subject</label>
                    <input id="dhsud-subject" type="text" class="form-control" value="${esc(data.subject || '')}">
                    <label class="form-label mt-2">Message (edit before saving draft)</label>
                    <textarea id="dhsud-body" class="form-control" rows="12">${esc(data.body || '')}</textarea>
                </div>
                <div class="col-lg-6">
                    <label class="form-label">Attachments to include</label>
                    <div class="list-group mb-3">${files}</div>
                    <label class="form-label">Files from Documents (minutes, FS, resolutions)</label>
                    <select id="dhsud-docs" class="form-select" multiple size="6">${docs}</select>
                    <p class="small text-muted mt-1">Matching GA minutes, election reports, and resolutions are pre-selected. Hold Ctrl/Cmd to add more.</p>
                    <div class="border rounded p-3 mb-3 bg-light">
                        <div class="fw-semibold mb-1">Officer e-sign</div>
                        ${sigList}
                        ${sigPad}
                    </div>
                    <p class="small mb-0"><i class="bi bi-info-circle me-1"></i>${esc(imapNote)}</p>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="button" class="btn btn-success" onclick="App.dhsudSaveDraft(false)">
                    <i class="bi bi-envelope-plus me-1"></i> Save as email draft (do not send)
                </button>
                <button type="button" class="btn btn-outline-secondary" onclick="App.dhsudSaveDraft(true)">
                    <i class="bi bi-download me-1"></i> Download .eml draft instead
                </button>
                ${sendBtn}
                ${notaryPrintBtn}
            </div>
            <div id="dhsud-draft-result" class="mt-3"></div>

            <hr>
            <h2 class="h6">Officers on GIS</h2>
            <div class="table-responsive mb-3">
                <table class="table table-sm"><thead><tr><th>Position</th><th>Name</th><th>Email</th></tr></thead><tbody>${officers}</tbody></table>
            </div>
            <h2 class="h6">Master list preview (first ${data.members_preview?.length || 0} of ${data.members_total || 0})</h2>
            <p class="small text-muted">Open the CSV/PDF above to review the full file before saving the draft.</p>
            <div class="table-responsive" style="max-height:320px;overflow:auto">
                <table class="table table-sm table-striped mb-0">
                    <thead><tr><th>#</th><th>Blk</th><th>Lot</th><th>Member</th><th>Standing</th><th>Occupant</th></tr></thead>
                    <tbody>${preview}</tbody>
                </table>
            </div>
        </div>
    </div>`;

    this.dhsudInitSigPad();
};

App.dhsudInitSigPad = function () {
    const canvas = document.getElementById('dhsud-sig-pad');
    this.dhsudSigPad = null;
    if (!canvas) return;
    if (typeof SignaturePad !== 'undefined') {
        this.dhsudSigPad = new SignaturePad(canvas, { backgroundColor: 'rgb(255,255,255)', penColor: 'rgb(0,0,0)' });
    } else {
        this.dhsudSigPad = this._createSimpleSignaturePad
            ? this._createSimpleSignaturePad(canvas)
            : null;
    }
};

App.dhsudSignPacket = async function () {
    const pkt = this.dhsudFilingState.packet;
    if (!pkt?.token) return;
    if (!this.dhsudSigPad || this.dhsudSigPad.isEmpty()) {
        this.showToast('Draw your signature first.', 'warning');
        return;
    }
    const name = `${this.user?.first_name || ''} ${this.user?.last_name || ''}`.trim();
    const res = await this.api('dhsud_sign_packet', {
        token: pkt.token,
        signature_data: this.dhsudSigPad.toDataURL('image/png'),
        signer_name: name,
        signer_title: document.getElementById('dhsud-sign-as')?.value || this.user?.role || '',
        sign_as: document.getElementById('dhsud-sign-as')?.value || '',
    });
    if (!res || res.status !== 'success') return;
    this.showToast(res.message || 'Signature saved.', 'success');
    if (res.data?.auto_send?.data?.mode === 'sent') {
        this.showToast('Master list was emailed to DHSUD after the last required e-sign.', 'success');
    }
    const reload = await this.api('dhsud_preview_packet', {
        packet_type: pkt.packet_type,
        fiscal_year: pkt.fiscal_year,
        token: pkt.token,
    });
    if (reload?.status === 'success') {
        this.dhsudFilingState.packet = reload.data;
        this.dhsudRenderPacket(reload.data);
    }
};

App.dhsudSelectedFiles = function () {
    return Array.from(document.querySelectorAll('[data-dhsud-file]:checked')).map(el => el.getAttribute('data-dhsud-file'));
};

App.dhsudSelectedDocs = function () {
    const sel = document.getElementById('dhsud-docs');
    if (!sel) return [];
    return Array.from(sel.selectedOptions).map(o => parseInt(o.value, 10)).filter(n => n > 0);
};

App.dhsudDraftPayload = function (saveEmlOnly) {
    const pkt = this.dhsudFilingState.packet;
    return {
        token: pkt.token,
        to: document.getElementById('dhsud-to')?.value.trim() || '',
        cc: document.getElementById('dhsud-cc')?.value.trim() || '',
        subject: document.getElementById('dhsud-subject')?.value.trim() || '',
        body: document.getElementById('dhsud-body')?.value || '',
        include: this.dhsudSelectedFiles(),
        document_ids: this.dhsudSelectedDocs(),
        save_eml_only: saveEmlOnly ? 1 : 0,
    };
};

App.dhsudSaveDraft = async function (saveEmlOnly) {
    const pkt = this.dhsudFilingState.packet;
    if (!pkt?.token) {
        alert('Generate the packet first.');
        return;
    }
    const include = this.dhsudSelectedFiles();
    if (!include.length) {
        alert('Keep at least one attachment checked so you can recheck it in the draft.');
        return;
    }
    const res = await this.api('dhsud_save_email_draft', this.dhsudDraftPayload(saveEmlOnly));
    if (!res) return;
    this.dhsudShowDelivery(res, pkt);
};

App.dhsudSendOrDraft = async function (saveDraft) {
    const pkt = this.dhsudFilingState.packet;
    if (!pkt?.token) {
        alert('Generate the packet first.');
        return;
    }
    const payload = this.dhsudDraftPayload(false);
    payload.save_draft = saveDraft ? 1 : 0;
    const res = await this.api('dhsud_send_packet', payload);
    if (!res) return;
    this.dhsudShowDelivery(res, pkt);
};

App.dhsudShowDelivery = async function (res, pkt) {
    const box = document.getElementById('dhsud-draft-result');
    const d = res.data || {};
    const emlUrl = d.eml_file ? this.dhsudFileUrl(d.token || pkt.token, d.eml_file) : '';
    const attList = (d.attachments || []).map(a => {
        const label = typeof a === 'string' ? a : (a.label || a.filename);
        const filename = typeof a === 'string' ? a : a.filename;
        return `<li>${this.sanitizeHTML(label)} <span class="text-muted">(${this.sanitizeHTML(filename || '')})</span></li>`;
    }).join('');
    const imapNote = d.imap_error ? `<div class="alert alert-secondary mt-2 mb-0 small">${this.sanitizeHTML(d.imap_error)}</div>` : '';
    const tone = d.mode === 'sent' ? 'success' : 'success';
    if (box) {
        box.innerHTML = `
            <div class="alert alert-${tone} mb-0">
                <div class="fw-semibold mb-1">${this.sanitizeHTML(res.message || 'Saved.')}</div>
                <div class="small">To: ${this.sanitizeHTML(d.to || '')}</div>
                <div class="small mb-2">${d.mode === 'sent' ? 'Files sent:' : 'Files in the draft:'}</div>
                <ul class="small mb-2">${attList}</ul>
                ${emlUrl ? `<a class="btn btn-sm btn-outline-success" href="${emlUrl}" target="_blank" rel="noopener">Download .eml to open as draft</a>` : ''}
                ${imapNote}
            </div>`;
    }
    const hist = await this.api('dhsud_list_filings', {}, 'GET', false);
    if (hist?.data) this.dhsudFilingState.history = hist.data;
};
