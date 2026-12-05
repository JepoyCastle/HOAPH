// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Events calendar, RSVP, attendance wizard.
 */
App.renderEventsPage = async function (container) {
                if (!this.isModuleEnabled('events')) return this.renderModuleDisabled(container, 'events');
                if (!this.hasAccess('events')) return this.renderAccessDenied(container);

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
                        <h1 class="h3 mb-0"><i class="bi bi-calendar-event me-2"></i>Events</h1>
                        <div class="d-flex gap-2">
                            <button class="btn btn-outline-secondary btn-sm" id="print-attendance-blank-btn" title="Print blank attendance sheet"><i class="bi bi-printer me-1"></i>Attendance Sheet</button>
                            ${this.hasAccess('events_edit') ? '<button class="btn btn-primary btn-sm" id="add-event-btn"><i class="bi bi-plus-circle me-1"></i>Create Event</button>' : ''}
                        </div>
                    </div>
                    <div id="events-ai-panel"></div>
                    <div id="events-list-container">
                        <div class="text-center py-4"><div class="spinner-border text-primary" role="status"></div></div>
                    </div>`;

                const result = await this.api('get_data', { type: 'events' }, 'GET');
                if (!result) return;
                this.eventsState.allData = result.data || [];

                // AI Insights
                // @ts-ignore
                try { const _ev = document.getElementById('events-ai-panel'); if (_ev && window.HOAInsights) _ev.innerHTML = HOAInsights.events(this.eventsState.allData) || ''; } catch(e) { console.warn('AI Events:', e); }

                this.renderEventsList(container);

                container.querySelector('#add-event-btn')?.addEventListener('click', () => this.showEventModal());
                container.querySelector('#print-attendance-blank-btn')?.addEventListener('click', () => this.showAttendanceWizard());
};

App.renderEventsList = function (container) {
                const listEl = container.querySelector('#events-list-container');
                const events = this.eventsState.allData;

                if (!events.length) {
                    listEl.innerHTML = `<div class="text-center text-muted py-5"><i class="bi bi-calendar-x" style="font-size:3rem;opacity:0.3"></i><p class="mt-2">No events yet. Create one to get started!</p></div>`;
                    return;
                }

                const catIconMap = {
                    general: '<i class="bi bi-calendar-event"></i>',
                    maintenance: '<i class="bi bi-tools"></i>',
                    social: '<i class="bi bi-people"></i>',
                    meeting: '<i class="bi bi-camera-video"></i>',
                    billing: '<i class="bi bi-cash-coin"></i>',
                    safety: '<i class="bi bi-shield-exclamation"></i>',
                };
                const defaultCatIcon = '<i class="bi bi-calendar-event"></i>';
                const catIcons = Object.fromEntries((this.getLookupOptions('event_category') || []).map(o => [o.lookup_key, catIconMap[o.lookup_key] || defaultCatIcon]));
                const recurrenceLabels = Object.fromEntries((this.getLookupOptions('event_recurrence') || []).filter(o => o.lookup_key !== 'none').map(o => [o.lookup_key, o.label]));

                listEl.innerHTML = `<div class="row g-3">${events.map(ev => {
                    const icon = catIcons[ev.category] || defaultCatIcon;
                    const endDate = ev.event_end_date && ev.event_end_date !== ev.event_date
                        ? ` \u2014 ${new Date(ev.event_end_date).toLocaleDateString()}`
                        : '';
                    const dateStr = new Date(ev.event_date).toLocaleDateString() + endDate;
                    const rsvpCount = ev.rsvp_count || 0;
                    const recurrenceBadge = ev.recurrence_type && ev.recurrence_type !== 'none'
                        ? `<span class="badge bg-info bg-opacity-10 text-info ms-1"><i class="bi bi-arrow-repeat me-1"></i>${recurrenceLabels[ev.recurrence_type] || ev.recurrence_type}${ev.recurrence_end_date ? ` until ${new Date(ev.recurrence_end_date).toLocaleDateString()}` : ''}</span>`
                        : '';
                    const bannerHtml = ev.banner_image
                        ? `<img src="${this.sanitizeHTML(ev.banner_image)}" class="card-img-top" style="height:160px;object-fit:cover" alt="">`
                        : `<div class="card-img-top d-flex align-items-center justify-content-center bg-light" style="height:100px"><span style="font-size:3rem">${icon}</span></div>`;

                    return `<div class="col-md-6 col-xl-4">
                        <div class="card h-100 shadow-sm">
                            ${bannerHtml}
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <h5 class="card-title mb-0">${this.sanitizeHTML(ev.title)}</h5>
                                    <span class="badge bg-light text-dark">${icon} ${(ev.category||'general').charAt(0).toUpperCase()+(ev.category||'general').slice(1)}</span>
                                </div>
                                <p class="text-muted small mb-2"><i class="bi bi-calendar3 me-1"></i>${dateStr}${ev.event_time ? ` \u2014 ${this.sanitizeHTML(ev.event_time)}` : ''}</p>
                                ${recurrenceBadge ? `<p class="mb-2">${recurrenceBadge}</p>` : ''}
                                ${ev.location ? `<p class="text-muted small mb-2"><i class="bi bi-geo-alt me-1"></i>${this.sanitizeHTML(ev.location)}</p>` : ''}
                                ${ev.description ? `<p class="small mb-2">${this.sanitizeHTML(ev.description).substring(0, 150)}${ev.description.length > 150 ? '\u2014' : ''}</p>` : ''}
                                <div class="d-flex align-items-center justify-content-between mt-auto">
                                    <span class="badge bg-success bg-opacity-10 text-success"><i class="bi bi-people-fill me-1"></i>${rsvpCount} RSVP${rsvpCount !== 1 ? 's' : ''}${ev.max_rsvp ? ` / ${ev.max_rsvp}` : ''}</span>
                                    <div>
                                        <button class="btn btn-sm btn-outline-primary view-rsvps-btn" data-id="${ev.id}" title="View RSVPs"><i class="bi bi-people"></i></button>
                                        <button class="btn btn-sm btn-outline-secondary print-attendance-btn ms-1" data-id="${ev.id}" title="Print Attendance Sheet"><i class="bi bi-printer"></i></button>
                                        ${this.hasAccess('events_edit') ? `<button class="btn btn-sm btn-outline-secondary edit-event-btn ms-1" data-id="${ev.id}" title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                                        ${this.hasAccess('events_delete') ? `<button class="btn btn-sm btn-outline-danger delete-event-btn ms-1" data-id="${ev.id}" title="Delete"><i class="bi bi-trash"></i></button>` : ''}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>`;
                }).join('')}</div>`;

                // Wire events
                listEl.querySelectorAll('.edit-event-btn').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const ev = this.eventsState.allData.find(e => String(e.id) === String(btn.dataset.id));
                        if (ev) this.showEventModal(ev);
                    });
                });
                listEl.querySelectorAll('.delete-event-btn').forEach(btn => {
                    btn.addEventListener('click', async () => {
                        if (!await App.notify.confirm('Delete this event?')) return;
                        const res = await this.api('delete_event', { id: btn.dataset.id }, 'POST');
                        if (res) { this.eventsState.allData = this.eventsState.allData.filter(e => String(e.id) !== String(btn.dataset.id)); this.renderEventsList(container); }
                    });
                });
                listEl.querySelectorAll('.view-rsvps-btn').forEach(btn => {
                    btn.addEventListener('click', () => this.showEventRsvps(btn.dataset.id));
                });
                listEl.querySelectorAll('.print-attendance-btn').forEach(btn => {
                    btn.addEventListener('click', () => {
                        const ev = this.eventsState.allData.find(e => String(e.id) === String(btn.dataset.id));
                        this.showAttendanceWizard(ev);
                    });
                });
};

App.showEventModal = function (ev = null) {
                const isEdit = !!ev;
                const title = isEdit ? 'Edit Event' : 'Create Event';
                const catOptions = this.buildLookupOptionsHTML('event_category', ev?.category || '');
                const recurrenceOptions = this.buildLookupOptionsHTML('event_recurrence', ev?.recurrence_type || 'none');

                this.renderModal({
                    id: 'event-modal', title, size: 'lg',
                    body: `<form id="event-form">
                        <input type="hidden" name="id" value="${ev ? ev.id : ''}">
                        <div class="mb-3"><label class="form-label">Title *</label><input type="text" class="form-control" name="title" value="${ev ? this.sanitizeHTML(ev.title) : ''}" required></div>
                        <div class="mb-3"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="3">${ev ? this.sanitizeHTML(ev.description || '') : ''}</textarea></div>
                        <div class="row mb-3">
                            <div class="col-md-4"><label class="form-label">Start Date *</label><input type="date" class="form-control" name="event_date" value="${ev ? ev.event_date : ''}" required></div>
                            <div class="col-md-4"><label class="form-label">End Date</label><input type="date" class="form-control" name="event_end_date" value="${ev ? ev.event_end_date || '' : ''}"></div>
                            <div class="col-md-4"><label class="form-label">Time</label><input type="text" class="form-control" name="event_time" value="${ev ? ev.event_time || '' : ''}" placeholder="e.g. 2:00 PM - 5:00 PM"></div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-4"><label class="form-label">Location</label><input type="text" class="form-control" name="location" value="${ev ? this.sanitizeHTML(ev.location || '') : ''}"></div>
                            <div class="col-md-4"><label class="form-label">Category</label><select class="form-select" name="category">${catOptions}</select></div>
                            <div class="col-md-4"><label class="form-label">Max RSVP</label><input type="number" class="form-control" name="max_rsvp" value="${ev ? ev.max_rsvp || '' : ''}" placeholder="Unlimited"></div>
                        </div>
                        <div class="row mb-3">
                            <div class="col-md-4"><label class="form-label">Recurrence</label><select class="form-select" name="recurrence_type" id="recurrence-type-select">${recurrenceOptions}</select></div>
                            <div class="col-md-4" id="recurrence-end-wrapper" style="${ev && ev.recurrence_type && ev.recurrence_type !== 'none' ? '' : 'display:none'}"><label class="form-label">Repeat Until</label><input type="date" class="form-control" name="recurrence_end_date" value="${ev ? ev.recurrence_end_date || '' : ''}"></div>
                        </div>
                        <div class="mb-3"><label class="form-label">Banner Image URL</label><input type="url" class="form-control" name="banner_image" value="${ev ? this.sanitizeHTML(ev.banner_image || '') : ''}" placeholder="https://..."></div>
                    </form>`,
                    footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                             <button type="button" class="btn btn-primary" id="save-event-btn">${isEdit ? 'Update' : 'Create'} Event</button>`
                });

                // Toggle recurrence end date visibility
                document.getElementById('recurrence-type-select').addEventListener('change', (e) => {
                    // @ts-ignore
                    document.getElementById('recurrence-end-wrapper').style.display = e.target.value !== 'none' ? '' : 'none';
                });

                document.getElementById('save-event-btn').addEventListener('click', async () => {
                    const form = document.getElementById('event-form');
                    // @ts-ignore
                    if (!form.checkValidity()) { form.reportValidity(); return; }
                    // @ts-ignore
                    const fd = new FormData(form);
                    const payload = Object.fromEntries(fd.entries());
                    const res = await this.api('save_event', payload, 'POST');
                    if (res) {
                        bootstrap.Modal.getInstance(document.getElementById('event-modal'))?.hide();
                        const data = await this.api('get_data', { type: 'events' }, 'GET');
                        if (data) { this.eventsState.allData = data.data || []; this.renderEventsList(document.getElementById('main-content')); }
                        this.showNotification(res.message || 'Event saved.', 'success');
                    }
                });
};

App.showEventRsvps = async function (eventId) {
                const result = await this.api('get_event_rsvps', { event_id: eventId }, 'GET');
                const ev = this.eventsState.allData.find(e => String(e.id) === String(eventId));
                const rsvps = result?.data || [];
                const statusColors = { going: 'success', maybe: 'warning', not_going: 'secondary' };
                const statusLabels = { going: 'Going', maybe: 'Maybe', not_going: 'Not Going' };

                this.renderModal({
                    id: 'rsvp-modal', title: `RSVPs \u2014 ${ev ? this.sanitizeHTML(ev.title) : 'Event'}`, size: 'md',
                    body: rsvps.length === 0
                        ? '<div class="text-center text-muted py-4"><i class="bi bi-people" style="font-size:2rem;opacity:0.3"></i><p class="mt-2">No RSVPs yet</p></div>'
                        : `<div class="table-responsive"><table class="table table-sm"><thead><tr><th scope="col">Name</th><th scope="col">Status</th><th scope="col">Date</th></tr></thead><tbody>${rsvps.map(r =>
                            `<tr><td>${this.sanitizeHTML(r.name)}</td><td><span class="badge bg-${statusColors[r.status] || 'secondary'}">${statusLabels[r.status] || r.status}</span></td><td class="text-muted small">${new Date(r.created_at).toLocaleDateString()}</td></tr>`
                          ).join('')}</tbody></table></div>
                        <div class="mt-2 text-muted small">Total: ${rsvps.length}${ev?.max_rsvp ? ` / ${ev.max_rsvp}` : ''}`,
                    footer: '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>'
                });
};

App.showAttendanceWizard = function (event = null) {
                const today = new Date().toISOString().slice(0,10);
                const evTitle = event ? this.sanitizeHTML(event.title) : '';
                const evDate = event?.event_date || '';
                const evTime = event?.event_time || '';
                const evLocation = event?.location || '';

                const body = `
                <div id="att-wizard">
                    <!-- Step 1: Sheet Type -->
                    <div class="att-step" data-step="1">
                        <h6 class="fw-bold mb-3"><span class="badge bg-primary rounded-pill me-2">1</span>Sheet Type</h6>
                        <div class="row g-2">
                            <div class="col-6">
                                <div class="card h-100 att-type-card border-primary" data-type="prefilled" role="button" style="cursor:pointer">
                                    <div class="card-body text-center py-3">
                                        <i class="bi bi-people-fill text-primary" style="font-size:2rem"></i>
                                        <div class="fw-semibold mt-1">Pre-filled</div>
                                        <small class="text-muted">Names from database</small>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="card h-100 att-type-card" data-type="blank" role="button" style="cursor:pointer">
                                    <div class="card-body text-center py-3">
                                        <i class="bi bi-journal text-secondary" style="font-size:2rem"></i>
                                        <div class="fw-semibold mt-1">Blank Template</div>
                                        <small class="text-muted">Numbered empty rows</small>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Step 2: Title & Details -->
                    <div class="att-step d-none" data-step="2">
                        <h6 class="fw-bold mb-3"><span class="badge bg-primary rounded-pill me-2">2</span>Title & Details</h6>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold">Sheet Title</label>
                            <input type="text" class="form-control form-control-sm" id="att-title" value="${evTitle || 'General Assembly'}" placeholder="e.g. General Assembly, Board Meeting, Training">
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Date</label>
                                <input type="date" class="form-control form-control-sm" id="att-date" value="${evDate || today}">
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Time</label>
                                <input type="text" class="form-control form-control-sm" id="att-time" value="${this.sanitizeHTML(evTime)}" placeholder="e.g. 2:00 PM - 5:00 PM">
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold">Venue / Location</label>
                            <input type="text" class="form-control form-control-sm" id="att-venue" value="${this.sanitizeHTML(evLocation)}" placeholder="e.g. Community Clubhouse">
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold">Orientation</label>
                                <select class="form-select form-select-sm" id="att-orientation">
                                    <option value="P">Portrait</option>
                                    <option value="L">Landscape</option>
                                </select>
                            </div>
                            <div class="col-6" id="att-blank-rows-wrap" style="display:none">
                                <label class="form-label small fw-semibold">Number of Rows</label>
                                <input type="number" class="form-control form-control-sm" id="att-blank-rows" value="50" min="10" max="500">
                            </div>
                        </div>
                    </div>

                    <!-- Step 3: Homeowner Filter (pre-filled only) -->
                    <div class="att-step d-none" data-step="3">
                        <h6 class="fw-bold mb-3"><span class="badge bg-primary rounded-pill me-2">3</span>Which Homeowners?</h6>
                        <div class="mb-3">
                            <div class="form-check mb-1"><input class="form-check-input" type="radio" name="att-filter" id="att-filter-all" value="all" checked><label class="form-check-label" for="att-filter-all">All billable homeowners</label></div>
                            <div class="form-check mb-1"><input class="form-check-input" type="radio" name="att-filter" id="att-filter-good" value="good_standing"><label class="form-check-label" for="att-filter-good">Good standing only</label></div>
                            <div class="form-check mb-1"><input class="form-check-input" type="radio" name="att-filter" id="att-filter-delinquent" value="delinquent"><label class="form-check-label" for="att-filter-delinquent">Delinquent only</label></div>
                            <div class="form-check mb-1"><input class="form-check-input" type="radio" name="att-filter" id="att-filter-on_terms" value="on_terms"><label class="form-check-label" for="att-filter-on_terms">On payment terms only</label></div>
                        </div>
                        <div id="att-snapshot-date-wrap" class="d-none">
                            <label class="form-label small fw-semibold">Use standing as of date <span class="text-muted">(from delinquency snapshots)</span></label>
                            <div class="input-group input-group-sm mb-1">
                                <input type="date" class="form-control" id="att-snapshot-date" value="${today}">
                                <span class="input-group-text"><i class="bi bi-clock-history"></i></span>
                            </div>
                            <small class="text-muted">Leave as today to use current live standing. Pick a past date to use that day's recorded snapshot.</small>
                        </div>
                        <hr class="my-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="att-use-pasalo" checked>
                            <label class="form-check-label small" for="att-use-pasalo">Use <strong>assumed by</strong> name for pasalo properties</label>
                        </div>
                    </div>

                    <!-- Step 4: Columns -->
                    <div class="att-step d-none" data-step="4">
                        <h6 class="fw-bold mb-3"><span class="badge bg-primary rounded-pill me-2">4</span>Columns</h6>
                        <p class="text-muted small mb-2">Select which columns to include:</p>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-no" checked disabled><label class="form-check-label" for="att-col-no"># (Row Number) <span class="text-muted">— always included</span></label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-blocklot" checked><label class="form-check-label" for="att-col-blocklot">Block / Lot</label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-name" checked><label class="form-check-label" for="att-col-name">Homeowner Name</label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-signature" checked><label class="form-check-label" for="att-col-signature">Signature</label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-timein"><label class="form-check-label" for="att-col-timein">Time In</label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-voting"><label class="form-check-label" for="att-col-voting">Vote / Poll</label></div>
                        <div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="att-col-remarks"><label class="form-check-label" for="att-col-remarks">Remarks</label></div>
                    </div>

                    <!-- Navigation -->
                    <div class="d-flex justify-content-between mt-3 pt-3 border-top">
                        <button class="btn btn-outline-secondary btn-sm d-none" id="att-prev-btn"><i class="bi bi-arrow-left me-1"></i>Back</button>
                        <div class="ms-auto d-flex gap-2">
                            <button class="btn btn-primary btn-sm" id="att-next-btn">Next <i class="bi bi-arrow-right ms-1"></i></button>
                            <button class="btn btn-success btn-sm d-none" id="att-generate-btn"><i class="bi bi-printer me-1"></i>Generate PDF</button>
                        </div>
                    </div>
                </div>`;

                this.renderModal({
                    id: 'att-wizard-modal',
                    title: '<i class="bi bi-printer me-2"></i>Attendance Sheet Wizard',
                    body,
                    size: 'md'
                });

                // Wizard state
                let currentStep = 1;
                let sheetType = 'prefilled';
                const totalSteps = () => sheetType === 'blank' ? 2 : 4;

                const updateStepVisibility = () => {
                    document.querySelectorAll('#att-wizard .att-step').forEach(el => {
                        // @ts-ignore
                        el.classList.toggle('d-none', parseInt(el.dataset.step) !== currentStep);
                    });
                    document.getElementById('att-prev-btn').classList.toggle('d-none', currentStep === 1);
                    document.getElementById('att-next-btn').classList.toggle('d-none', currentStep >= totalSteps());
                    document.getElementById('att-generate-btn').classList.toggle('d-none', currentStep < totalSteps());
                    // Show blank rows input only for blank type on step 2
                    document.getElementById('att-blank-rows-wrap').style.display = sheetType === 'blank' ? '' : 'none';
                };

                // Step 1: Card selection
                document.querySelectorAll('.att-type-card').forEach(card => {
                    card.addEventListener('click', () => {
                        document.querySelectorAll('.att-type-card').forEach(c => c.classList.remove('border-primary'));
                        card.classList.add('border-primary');
                        // @ts-ignore
                        sheetType = card.dataset.type;
                        updateStepVisibility();
                    });
                });

                // Step 3: Show snapshot date picker when filtering by standing
                document.querySelectorAll('input[name="att-filter"]').forEach(r => {
                    r.addEventListener('change', () => {
                        // @ts-ignore
                        const isStandingFilter = r.value !== 'all';
                        document.getElementById('att-snapshot-date-wrap').classList.toggle('d-none', !isStandingFilter);
                    });
                });

                // Navigation
                document.getElementById('att-next-btn').addEventListener('click', () => {
                    if (sheetType === 'blank' && currentStep === 1) currentStep = 2;
                    else if (sheetType === 'blank' && currentStep === 2) return;
                    else currentStep++;
                    // For blank type, skip steps 3 & 4
                    if (sheetType === 'blank' && currentStep > 2) currentStep = 2;
                    updateStepVisibility();
                });
                document.getElementById('att-prev-btn').addEventListener('click', () => {
                    if (sheetType === 'blank' && currentStep === 2) currentStep = 1;
                    else currentStep--;
                    if (currentStep < 1) currentStep = 1;
                    updateStepVisibility();
                });

                // Generate
                document.getElementById('att-generate-btn').addEventListener('click', () => {
                    const params = new URLSearchParams();
                    params.set('action', 'print_attendance_sheet');
                    params.set('sheet_type', sheetType);
                    // @ts-ignore
                    params.set('title', document.getElementById('att-title').value || 'Attendance Sheet');
                    // @ts-ignore
                    params.set('date', document.getElementById('att-date').value || '');
                    // @ts-ignore
                    params.set('time', document.getElementById('att-time').value || '');
                    // @ts-ignore
                    params.set('venue', document.getElementById('att-venue').value || '');
                    // @ts-ignore
                    params.set('orientation', document.getElementById('att-orientation').value || 'P');

                    if (event?.id) params.set('event_id', event.id);

                    if (sheetType === 'blank') {
                        // @ts-ignore
                        params.set('blank_rows', document.getElementById('att-blank-rows').value || '50');
                    } else {
                        // Pre-filled options
                        // @ts-ignore
                        const filter = document.querySelector('input[name="att-filter"]:checked')?.value || 'all';
                        params.set('standing_filter', filter);
                        if (filter !== 'all') {
                            // @ts-ignore
                            params.set('snapshot_date', document.getElementById('att-snapshot-date').value || '');
                        }
                        // @ts-ignore
                        params.set('use_pasalo', document.getElementById('att-use-pasalo').checked ? '1' : '0');

                        // Columns
                        const cols = [];
                        // @ts-ignore
                        if (document.getElementById('att-col-blocklot').checked) cols.push('blocklot');
                        // @ts-ignore
                        if (document.getElementById('att-col-name').checked) cols.push('name');
                        // @ts-ignore
                        if (document.getElementById('att-col-signature').checked) cols.push('signature');
                        // @ts-ignore
                        if (document.getElementById('att-col-timein').checked) cols.push('timein');
                        // @ts-ignore
                        if (document.getElementById('att-col-voting').checked) cols.push('voting');
                        // @ts-ignore
                        if (document.getElementById('att-col-remarks').checked) cols.push('remarks');
                        params.set('columns', cols.join(','));
                    }

                    bootstrap.Modal.getInstance(document.getElementById('att-wizard-modal'))?.hide();
                    window.open('php/api.php?' + params.toString(), '_blank');
                });

                updateStepVisibility();
};
