// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Letter Templates — officer correspondence editor, save/load, bulk PDF.
 */
App.renderLetterTemplatesPage = async function (container) {
                if (!this.isModuleEnabled('letter_templates')) return this.renderModuleDisabled(container, 'letter_templates');
                if (!this.hasAccess('letter_templates')) return this.renderAccessDenied(container);

                // Available placeholders
                const placeholders = [
                    { tag: '[Full Name]', label: 'Full Name', desc: 'Owner first + last name' },
                    { tag: '[First Name]', label: 'First Name', desc: 'Owner first name' },
                    { tag: '[Last Name]', label: 'Last Name', desc: 'Owner last name' },
                    { tag: '[Block and Lot]', label: 'Block & Lot', desc: 'e.g. Blk 1 Lot 5' },
                    { tag: '[Block]', label: 'Block', desc: 'Block number only' },
                    { tag: '[Lot]', label: 'Lot', desc: 'Lot number only' },
                    { tag: '[Outstanding Balance]', label: 'Outstanding Balance', desc: 'Amount owed (PHP)' },
                    { tag: '[NoOfUnpaidMonths]', label: 'Unpaid Months', desc: 'Count of unpaid months' },
                    { tag: '[Standing]', label: 'Standing', desc: 'Good Standing / Delinquent / N/A' },
                    { tag: '[Lot Area]', label: 'Lot Area', desc: 'Area in sqm' },
                    { tag: '[Model]', label: 'House Model', desc: 'Property model' },
                    { tag: '[Move In Date]', label: 'Move In Date', desc: 'Move-in date' },
                    { tag: '[Acceptance Date]', label: 'Acceptance Date', desc: "Buyer's acceptance date" },
                    { tag: '[Email]', label: 'Email', desc: 'Owner email' },
                    { tag: '[Phone]', label: 'Phone', desc: 'Owner phone' },
                    { tag: '[Date]', label: 'Letter Date', desc: 'Date of the letter' },
                    { tag: '[Advance Payment]', label: 'Advance Payment', desc: 'Advance/credit amount' },
                    { tag: '[Property ID]', label: 'Property ID', desc: 'System property ID' },
                ];

                container.innerHTML = `
                <div class="pt-3 pb-2 mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h1 class="h3 mb-0"><i class="bi bi-envelope-paper me-2"></i>Letter Templates</h1>
                        <div class="d-flex gap-2">
                            <select id="lt-load-select" class="form-select form-select-sm" style="width:220px">
                                <option value="">\u2014 Load a saved template \u2014</option>
                            </select>
                            <button class="btn btn-outline-danger btn-sm" id="lt-delete-btn" style="display:none" title="Delete template"><i class="bi bi-trash"></i></button>
                        </div>
                    </div>

                    <div id="letter-templates-ai-panel"></div>

                    <div class="row g-3">
                        <!-- LEFT: Editor -->
                        <div class="col-lg-9">
                            <div class="card shadow-sm">
                                <div class="card-body">
                                    <div class="row g-2 mb-3">
                                        <div class="col-md-6">
                                            <label class="form-label fw-semibold">Template Name</label>
                                            <input type="text" id="lt-name" class="form-control form-control-sm" placeholder="e.g. General Assembly Notice">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label fw-semibold">Subject</label>
                                            <input type="text" id="lt-subject" class="form-control form-control-sm" placeholder="e.g. General Assembly">
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold">Letter Body <small class="text-muted">(drag placeholders from the right panel into the editor)</small></label>
                                        <textarea id="letter-body-editor"></textarea>
                                    </div>
                                    <div class="row g-2 mb-3">
                                        <div class="col-md-4">
                                            <label class="form-label fw-semibold">Signatory Name</label>
                                            <input type="text" id="lt-sign-name" class="form-control form-control-sm" placeholder="e.g. Juan Dela Cruz">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label fw-semibold">Signatory Title</label>
                                            <input type="text" id="lt-sign-title" class="form-control form-control-sm" placeholder="e.g. President / Board of Directors">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label fw-semibold">Letter Date</label>
                                            <input type="date" id="lt-date" class="form-control form-control-sm">
                                        </div>
                                    </div>
                                    <div class="d-flex gap-2 justify-content-end">
                                        <button class="btn btn-outline-secondary btn-sm" id="lt-save-btn"><i class="bi bi-save me-1"></i>Save Template</button>
                                        <button class="btn btn-outline-info btn-sm" id="lt-email-btn"><i class="bi bi-send me-1"></i>Send via Email</button>
                                        <button class="btn btn-primary btn-sm" id="lt-generate-btn"><i class="bi bi-file-earmark-pdf me-1"></i>Generate Bulk Letters</button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- RIGHT: Placeholders -->
                        <div class="col-lg-3">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light py-2">
                                    <h6 class="mb-0"><i class="bi bi-braces me-1"></i>Placeholders</h6>
                                    <small class="text-muted">Drag into the letter body</small>
                                </div>
                                <div class="card-body p-2" style="max-height:500px;overflow-y:auto">
                                    ${placeholders.map(p => `
                                        <div class="lt-placeholder-chip d-flex align-items-center px-2 py-1 mb-1 rounded border bg-white" 
                                             draggable="true" data-tag="${this.sanitizeHTML(p.tag)}" 
                                             style="cursor:grab;font-size:.8rem;user-select:none"
                                             title="${this.sanitizeHTML(p.desc)}">
                                            <code class="text-primary me-auto">${this.sanitizeHTML(p.tag)}</code>
                                            <small class="text-muted ms-1" style="font-size:.65rem">${this.sanitizeHTML(p.label)}</small>
                                        </div>
                                    `).join('')}
                                </div>
                            </div>

                            <div class="card shadow-sm mt-3">
                                <div class="card-header bg-light py-2">
                                    <h6 class="mb-0"><i class="bi bi-funnel me-1"></i>Recipients</h6>
                                </div>
                                <div class="card-body p-2">
                                    <select id="lt-filter" class="form-select form-select-sm mb-2">
                                        <option value="general">General Letter (No Recipient)</option>
                                        <option value="all" selected>All Homeowners</option>
                                        <option value="good_standing">Good Standing Only</option>
                                        <option value="delinquent">Delinquent Only</option>
                                        <option value="not_na">All Billable (excl. N/A)</option>
                                        <option value="by_block">Specific Block(s)...</option>
                                        <option value="custom">Custom Homeowners...</option>
                                    </select>
                                    <div id="lt-general-info" style="display:none" class="alert alert-info py-1 px-2 mb-2 small">
                                        <i class="bi bi-info-circle me-1"></i>One letter will be generated without any recipient details. Placeholders will not be replaced.
                                    </div>
                                    <div id="lt-block-picker" style="display:none" class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Select Block(s)</label>
                                        <div id="lt-blocks" class="d-flex flex-wrap gap-1 border rounded p-2" style="max-height:130px;overflow-y:auto">
                                            <span class="text-muted small">Loading...</span>
                                        </div>
                                        <div class="mt-1 d-flex gap-1">
                                            <button type="button" class="btn btn-outline-secondary btn-sm" id="lt-blk-all-btn">All</button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm" id="lt-blk-none-btn">None</button>
                                        </div>
                                    </div>
                                    <div id="lt-custom-picker" style="display:none" class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Select Homeowners</label>
                                        <input type="text" id="lt-custom-search" class="form-control form-control-sm mb-1" placeholder="Search by name, block or lot...">
                                        <div id="lt-custom-list" class="border rounded p-2" style="max-height:200px;overflow-y:auto">
                                            <span class="text-muted small">Loading...</span>
                                        </div>
                                        <div class="mt-1 d-flex gap-1 align-items-center">
                                            <button type="button" class="btn btn-outline-secondary btn-sm" id="lt-cust-all-btn">All</button>
                                            <button type="button" class="btn btn-outline-secondary btn-sm" id="lt-cust-none-btn">None</button>
                                            <span id="lt-cust-count" class="ms-2 text-muted small"></span>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block">Applied to both PDF generation and email sending.</small>
                                </div>
                            </div>

                            <!-- Homeowners List Attachment -->
                            <div class="card shadow-sm mt-3">
                                <div class="card-header bg-light py-2">
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" id="lt-attach-attendance">
                                        <label class="form-check-label fw-semibold" for="lt-attach-attendance">
                                            <i class="bi bi-list-check me-1"></i>Attach Homeowners List
                                        </label>
                                    </div>
                                </div>
                                <div class="card-body p-2" id="lt-attendance-options" style="display:none">
                                    <div class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Sheet Title</label>
                                        <input type="text" id="lt-att-title" class="form-control form-control-sm" value="" placeholder="e.g. Attendance Sheet, Survey Response Form, etc.">
                                    </div>
                                    <div class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Homeowners Filter</label>
                                        <select id="lt-att-filter" class="form-select form-select-sm">
                                            <option value="same">Same as Letter Recipients</option>
                                            <option value="all">All Billable Homeowners</option>
                                            <option value="good_standing">Good Standing Only</option>
                                            <option value="delinquent">Delinquent Only</option>
                                            <option value="on_terms">On Payment Terms</option>
                                        </select>
                                    </div>
                                    <div class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Orientation</label>
                                        <select id="lt-att-orientation" class="form-select form-select-sm">
                                            <option value="P">Portrait</option>
                                            <option value="L" selected>Landscape</option>
                                        </select>
                                    </div>
                                    <div class="mb-2">
                                        <label class="form-label form-label-sm fw-semibold mb-1">Columns <small class="text-muted fw-normal">(drag to reorder)</small></label>
                                        <ul id="lt-col-sortable" class="list-unstyled mb-1" style="font-size:.78rem">
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="blocklot">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="blocklot" id="ltac-bl" checked>
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-bl">Block/Lot</label>
                                            </li>
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="name">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="name" id="ltac-nm" checked>
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-nm">Name</label>
                                            </li>
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="timein">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="timein" id="ltac-ti">
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-ti">Time In</label>
                                            </li>
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="voting">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="voting" id="ltac-vt">
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-vt">Voting</label>
                                            </li>
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="remarks">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="remarks" id="ltac-rm">
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-rm">Remarks</label>
                                            </li>
                                            <li class="lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light" draggable="true" data-col="signature">
                                                <span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>
                                                <input class="form-check-input lt-att-col mt-0" type="checkbox" value="signature" id="ltac-sg" checked>
                                                <label class="form-check-label flex-grow-1 mb-0" for="ltac-sg">Signature</label>
                                            </li>
                                        </ul>
                                        <button type="button" id="lt-add-blank-col" class="btn btn-outline-secondary btn-sm" style="font-size:.72rem"><i class="bi bi-plus-circle me-1"></i>Add Blank Column</button>
                                        <div id="lt-voting-options" class="mt-2 ms-3 ps-2 border-start" style="display:none">
                                            <label class="form-label form-label-sm fw-semibold mb-1" style="font-size:.75rem">Voting Column Style</label>
                                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="ltVotingStyle" id="ltac-vt-yesno" value="yesno" checked><label class="form-check-label" for="ltac-vt-yesno" style="font-size:.78rem">YES / NO columns</label></div>
                                            <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="ltVotingStyle" id="ltac-vt-poll" value="poll"><label class="form-check-label" for="ltac-vt-poll" style="font-size:.78rem">Single Vote/Poll column</label></div>
                                        </div>
                                    </div>
                                    <small class="text-muted d-block">Attendance sheet pages will be appended after the letter(s).</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Generate Letters Modal -->
                <div class="modal fade" id="lt-generate-modal" tabindex="-1">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Generate Bulk Letters</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div id="lt-gen-status" class="text-center py-4">
                                    <div class="spinner-border text-primary mb-2"></div>
                                    <p class="text-muted">Generating PDF...</p>
                                </div>
                                <div id="lt-gen-result" class="d-none text-center py-4"></div>
                            </div>
                        </div>
                    </div>
                </div>`;

                // AI Analysis panel for Letter Templates
                // @ts-ignore
                try { const _lt = document.getElementById('letter-templates-ai-panel'); if (_lt && window.HOAInsights) _lt.innerHTML = HOAInsights.letterTemplates([]) || ''; } catch(e) { console.warn('AI Letter Templates:', e); }

                // Set default date to today
                // @ts-ignore
                document.getElementById('lt-date').value = new Date().toISOString().split('T')[0];

                // Block picker: load blocks lazily when "Specific Block(s)" is selected
                const ltBlocksEl = document.getElementById('lt-blocks');
                const ltLoadBlocks = async () => {
                    if (ltBlocksEl.dataset.loaded) return;
                    try {
                        const res = await this.api('get_distinct_blocks', {}, 'GET');
                        if (res && res.data && res.data.length) {
                            ltBlocksEl.innerHTML = res.data.map(b =>
                                `<div class="form-check me-2"><input class="form-check-input lt-blk-chk" type="checkbox" value="${this.sanitizeHTML(b)}" id="ltblk-${this.sanitizeHTML(b)}"><label class="form-check-label" for="ltblk-${this.sanitizeHTML(b)}">Block ${this.sanitizeHTML(b)}</label></div>`
                            ).join('');
                        } else { ltBlocksEl.innerHTML = '<span class="text-muted small">No blocks found.</span>'; }
                        ltBlocksEl.dataset.loaded = '1';
                    } catch { ltBlocksEl.innerHTML = '<span class="text-danger small">Failed to load.</span>'; }
                };
                // Custom homeowner picker state
                let ltAllHomeowners = [];
                const ltSelectedIds = new Set(); // persistent selection across search re-renders
                const ltCustomList = document.getElementById('lt-custom-list');
                const ltCustomSearch = document.getElementById('lt-custom-search');
                const ltCustCount = document.getElementById('lt-cust-count');

                const ltUpdateCustCount = () => {
                    ltCustCount.textContent = ltSelectedIds.size > 0 ? `${ltSelectedIds.size} selected` : '';
                };

                const ltRenderCustomList = (filter) => {
                    const q = (filter || '').toLowerCase();
                    const filtered = q
                        ? ltAllHomeowners.filter(h =>
                            (`${h.first_name} ${h.last_name}`).toLowerCase().includes(q) ||
                            (h.block && String(h.block).toLowerCase().includes(q)) ||
                            (h.lot && String(h.lot).toLowerCase().includes(q)))
                        : ltAllHomeowners;
                    if (!filtered.length) {
                        ltCustomList.innerHTML = '<span class="text-muted small">No homeowners found.</span>';
                        ltUpdateCustCount();
                        return;
                    }
                    ltCustomList.innerHTML = filtered.map(h => {
                        const id = String(h.property_id);
                        const label = `${h.first_name || ''} ${h.last_name || ''}`.trim() || '(No Name)';
                        const loc = `Blk ${h.block || '?'} Lot ${h.lot || '?'}`;
                        const chk = ltSelectedIds.has(id) ? 'checked' : '';
                        return `<div class="form-check py-1 border-bottom" style="font-size:.8rem">
                            <input class="form-check-input lt-cust-chk" type="checkbox" value="${this.sanitizeHTML(id)}" id="ltcust-${this.sanitizeHTML(id)}" ${chk}>
                            <label class="form-check-label d-flex flex-column" for="ltcust-${this.sanitizeHTML(id)}">
                                <span class="fw-semibold">${this.sanitizeHTML(label)}</span>
                                <span class="text-muted" style="font-size:.7rem">${this.sanitizeHTML(loc)}${h.email ? ' \u2014 ' + this.sanitizeHTML(h.email) : ''}</span>
                            </label>
                        </div>`;
                    }).join('');
                    ltCustomList.querySelectorAll('.lt-cust-chk').forEach(c => {
                        c.addEventListener('change', () => {
                            // @ts-ignore
                            if (c.checked) ltSelectedIds.add(c.value);
                            // @ts-ignore
                            else ltSelectedIds.delete(c.value);
                            ltUpdateCustCount();
                        });
                    });
                    ltUpdateCustCount();
                };

                const ltLoadCustomHomeowners = async () => {
                    // @ts-ignore
                    if (ltAllHomeowners.length) { ltRenderCustomList(ltCustomSearch.value); return; }
                    try {
                        const res = await this.api('get_letter_homeowners', {}, 'GET');
                        ltAllHomeowners = (res && res.data) ? res.data : [];
                        ltRenderCustomList('');
                    } catch { ltCustomList.innerHTML = '<span class="text-danger small">Failed to load homeowners.</span>'; }
                };

                document.getElementById('lt-filter').addEventListener('change', async function() {
                    // @ts-ignore
                    const v = this.value;
                    document.getElementById('lt-block-picker').style.display = v === 'by_block' ? '' : 'none';
                    document.getElementById('lt-custom-picker').style.display = v === 'custom' ? '' : 'none';
                    document.getElementById('lt-general-info').style.display = v === 'general' ? '' : 'none';
                    if (v === 'by_block') await ltLoadBlocks();
                    if (v === 'custom') await ltLoadCustomHomeowners();
                });

                // Attendance sheet toggle
                document.getElementById('lt-attach-attendance').addEventListener('change', function() {
                    // @ts-ignore
                    document.getElementById('lt-attendance-options').style.display = this.checked ? '' : 'none';
                });
                // Voting checkbox — show/hide voting style sub-options
                document.getElementById('ltac-vt').addEventListener('change', function() {
                    // @ts-ignore
                    document.getElementById('lt-voting-options').style.display = this.checked ? '' : 'none';
                });

                // --- Sortable column list (drag & drop) ---
                const colList = document.getElementById('lt-col-sortable');
                let dragItem = null;
                const initSortable = (container) => {
                    container.addEventListener('dragstart', e => {
                        const li = e.target.closest('.lt-col-item');
                        if (!li) return;
                        dragItem = li;
                        li.style.opacity = '0.4';
                        e.dataTransfer.effectAllowed = 'move';
                    });
                    container.addEventListener('dragend', e => {
                        const li = e.target.closest('.lt-col-item');
                        if (li) li.style.opacity = '';
                        dragItem = null;
                        container.querySelectorAll('.lt-col-item').forEach(el => el.classList.remove('border-primary'));
                    });
                    container.addEventListener('dragover', e => {
                        e.preventDefault();
                        e.dataTransfer.dropEffect = 'move';
                        const target = e.target.closest('.lt-col-item');
                        if (target && target !== dragItem) {
                            container.querySelectorAll('.lt-col-item').forEach(el => el.classList.remove('border-primary'));
                            target.classList.add('border-primary');
                        }
                    });
                    container.addEventListener('drop', e => {
                        e.preventDefault();
                        const target = e.target.closest('.lt-col-item');
                        if (target && dragItem && target !== dragItem) {
                            const items = [...container.querySelectorAll('.lt-col-item')];
                            const dragIdx = items.indexOf(dragItem);
                            const dropIdx = items.indexOf(target);
                            if (dragIdx < dropIdx) target.after(dragItem);
                            else target.before(dragItem);
                        }
                        container.querySelectorAll('.lt-col-item').forEach(el => el.classList.remove('border-primary'));
                    });
                };
                initSortable(colList);

                // Add blank column button
                let blankColCounter = 0;
                document.getElementById('lt-add-blank-col').addEventListener('click', () => {
                    blankColCounter++;
                    const li = document.createElement('li');
                    li.className = 'lt-col-item d-flex align-items-center gap-1 px-2 py-1 mb-1 border rounded bg-light';
                    li.draggable = true;
                    li.dataset.col = 'blank';
                    const lbl = 'Blank Column';
                    li.innerHTML = '<span class="lt-drag-handle text-muted" style="cursor:grab;font-size:.7rem">⠿</span>'
                        + '<input class="form-check-input lt-att-col mt-0" type="checkbox" value="blank" checked>'
                        + '<span class="flex-grow-1" style="font-size:.78rem;color:#888;font-style:italic">' + lbl + '</span>'
                        + '<button type="button" class="btn-close btn-close-sm ms-1" style="font-size:.55rem" title="Remove"></button>';
                    li.querySelector('.btn-close').addEventListener('click', () => li.remove());
                    colList.appendChild(li);
                });
                document.getElementById('lt-blk-all-btn').addEventListener('click', () =>
                    // @ts-ignore
                    document.querySelectorAll('#lt-blocks .lt-blk-chk').forEach(c => c.checked = true));
                document.getElementById('lt-blk-none-btn').addEventListener('click', () =>
                    // @ts-ignore
                    document.querySelectorAll('#lt-blocks .lt-blk-chk').forEach(c => c.checked = false));
                document.getElementById('lt-cust-all-btn').addEventListener('click', () => {
                    // Select all currently visible + all homeowners if no search query
                    // @ts-ignore
                    const q = ltCustomSearch.value.trim();
                    if (q) {
                        // Only select visible items
                        document.querySelectorAll('#lt-custom-list .lt-cust-chk').forEach(c => {
                            // @ts-ignore
                            c.checked = true;
                            // @ts-ignore
                            ltSelectedIds.add(c.value);
                        });
                    } else {
                        ltAllHomeowners.forEach(h => ltSelectedIds.add(String(h.property_id)));
                        ltRenderCustomList('');
                        return;
                    }
                    ltUpdateCustCount();
                });
                document.getElementById('lt-cust-none-btn').addEventListener('click', () => {
                    ltSelectedIds.clear();
                    // @ts-ignore
                    document.querySelectorAll('#lt-custom-list .lt-cust-chk').forEach(c => c.checked = false);
                    ltUpdateCustCount();
                });
                // @ts-ignore
                ltCustomSearch.addEventListener('input', () => ltRenderCustomList(ltCustomSearch.value));

                // "Send via Email" handler
                document.getElementById('lt-email-btn').addEventListener('click', async () => {
                    // @ts-ignore
                    const ed = tinymce.get('letter-body-editor');
                    const body = ed ? ed.getContent() : '';
                    if (!body.trim()) { this.showToast('Letter body is empty.', 'warning'); return; }
                    // @ts-ignore
                    const ltFilter = document.getElementById('lt-filter').value;
                    const ltBlocks = ltFilter === 'by_block'
                        // @ts-ignore
                        ? [...document.querySelectorAll('#lt-blocks .lt-blk-chk:checked')].map(c => c.value)
                        : [];
                    const ltPropertyIds = ltFilter === 'custom' ? [...ltSelectedIds] : [];
                    if (ltFilter === 'by_block' && ltBlocks.length === 0) {
                        this.showToast('Please select at least one block.', 'warning'); return;
                    }
                    if (ltFilter === 'custom' && ltPropertyIds.length === 0) {
                        this.showToast('Please select at least one homeowner.', 'warning'); return;
                    }
                    const payload = {
                        filter: ltFilter,
                        blocks: ltBlocks,
                        property_ids: ltPropertyIds,
                        // @ts-ignore
                        subject: document.getElementById('lt-subject').value.trim(),
                        // @ts-ignore
                        sign_name: document.getElementById('lt-sign-name').value.trim(),
                        // @ts-ignore
                        sign_title: document.getElementById('lt-sign-title').value.trim(),
                        // @ts-ignore
                        letter_date: document.getElementById('lt-date').value || '',
                    };
                    try {
                        const res = await this.api('get_recipients_for_announcement', payload, 'POST');
                        if (!res || !res.data || res.data.length === 0) {
                            this.showToast('No recipients found for the selected filter.', 'info'); return;
                        }
                        const items = res.data.map(r => ({
                            type: 'letter', email: r.email,
                            label: r.first_name ? `${r.first_name} ${r.last_name}`.trim() : r.email,
                            payload: {
                                body, subject: payload.subject,
                                sign_name: payload.sign_name, sign_title: payload.sign_title,
                                letter_date: payload.letter_date, property_id: r.property_id
                            }
                        }));
                        this.enqueueEmails(items, 'Letter Email');
                    } catch (err) { this.showToast(err.message || 'Failed.', 'danger'); }
                });

                // Init TinyMCE
                // @ts-ignore
                let letterEditor = null;
                // @ts-ignore
                tinymce.init({
                    selector: '#letter-body-editor',
                    base_url: 'https://cdn.jsdelivr.net/npm/tinymce@5.10.9',
                    suffix: '.min',
                    height: 400,
                    menubar: true,
                    plugins: 'lists link table code wordcount',
                    toolbar: 'undo redo | formatselect fontsizeselect | bold italic underline | alignleft aligncenter alignright alignjustify | bullist numlist outdent indent | link table | code',
                    paste_as_text: false,
                    content_style: 'body { font-family: Helvetica, Arial, sans-serif; font-size: 11pt; line-height: 1.4; }',
                    setup: (editor) => {
                        editor.on('init', () => {
                            letterEditor = editor;

                            // Enable drop on the editor
                            editor.dom.bind(editor.getBody(), 'dragover', (e) => { e.preventDefault(); });
                            editor.dom.bind(editor.getBody(), 'drop', (e) => {
                                e.preventDefault();
                                const tag = e.dataTransfer.getData('text/plain');
                                if (tag && tag.startsWith('[') && tag.endsWith(']')) {
                                    // Insert at drop position
                                    const rng = editor.dom.doc.caretRangeFromPoint
                                        ? editor.dom.doc.caretRangeFromPoint(e.clientX, e.clientY) : null;
                                    if (rng) {
                                        editor.selection.setRng(rng);
                                    }
                                    editor.insertContent('<strong>' + editor.dom.encode(tag) + '</strong>');
                                }
                            });
                        });
                    }
                });

                // Drag events for placeholder chips
                container.querySelectorAll('.lt-placeholder-chip').forEach(chip => {
                    chip.addEventListener('dragstart', (e) => {
                        e.dataTransfer.setData('text/plain', chip.dataset.tag);
                        e.dataTransfer.effectAllowed = 'copy';
                        chip.style.opacity = '0.5';
                    });
                    // @ts-ignore
                    chip.addEventListener('dragend', (e) => { chip.style.opacity = '1'; });
                    // Also support click-to-insert
                    chip.addEventListener('click', () => {
                        // @ts-ignore
                        const ed = tinymce.get('letter-body-editor');
                        if (ed) ed.insertContent('<strong>' + ed.dom.encode(chip.dataset.tag) + '</strong>');
                    });
                });

                // Load templates
                const loadTemplates = async () => {
                    const sel = document.getElementById('lt-load-select');
                    try {
                        const res = await this.api('get_letter_templates', {}, 'GET');
                        sel.innerHTML = '<option value="">\u2014 Load a saved template \u2014</option>';
                        if (res && res.data) {
                            res.data.forEach(t => {
                                const opt = document.createElement('option');
                                opt.value = t.id;
                                opt.textContent = t.name + (t.subject ? ' \u2014 ' + t.subject : '');
                                opt.dataset.tpl = JSON.stringify(t);
                                sel.appendChild(opt);
                            });
                        }
                    } catch (e) { /* ignore */ }
                };
                await loadTemplates();

                // Load template on selection
                document.getElementById('lt-load-select').addEventListener('change', (e) => {
                    // @ts-ignore
                    const opt = e.target.selectedOptions[0];
                    const delBtn = document.getElementById('lt-delete-btn');
                    if (!opt || !opt.dataset.tpl) {
                        delBtn.style.display = 'none';
                        return;
                    }
                    const tpl = JSON.parse(opt.dataset.tpl);
                    // @ts-ignore
                    document.getElementById('lt-name').value = tpl.name || '';
                    // @ts-ignore
                    document.getElementById('lt-subject').value = tpl.subject || '';
                    // @ts-ignore
                    document.getElementById('lt-sign-name').value = tpl.sign_name || '';
                    // @ts-ignore
                    document.getElementById('lt-sign-title').value = tpl.sign_title || '';
                    // @ts-ignore
                    const ed = tinymce.get('letter-body-editor');
                    if (ed) ed.setContent(tpl.body || '');
                    delBtn.style.display = '';
                    delBtn.dataset.id = tpl.id;
                });

                // Save template
                document.getElementById('lt-save-btn').addEventListener('click', async () => {
                    // @ts-ignore
                    const ed = tinymce.get('letter-body-editor');
                    // @ts-ignore
                    const name = document.getElementById('lt-name').value.trim();
                    if (!name) { this.showToast('Template name is required.', 'warning'); return; }
                    const payload = {
                        name,
                        // @ts-ignore
                        subject: document.getElementById('lt-subject').value.trim(),
                        body: ed ? ed.getContent() : '',
                        // @ts-ignore
                        sign_name: document.getElementById('lt-sign-name').value.trim(),
                        // @ts-ignore
                        sign_title: document.getElementById('lt-sign-title').value.trim(),
                    };
                    // If editing existing template, include id
                    const sel = document.getElementById('lt-load-select');
                    // @ts-ignore
                    if (sel.value) payload.id = sel.value;
                    try {
                        const res = await this.api('save_letter_template', payload);
                        this.showToast(res.message || 'Template saved.', 'success');
                        await loadTemplates();
                        if (res.id) {
                            // @ts-ignore
                            sel.value = res.id;
                            document.getElementById('lt-delete-btn').style.display = '';
                            document.getElementById('lt-delete-btn').dataset.id = res.id;
                        }
                    } catch (e) { this.showToast(e.message || 'Save failed.', 'danger'); }
                });

                // Delete template
                document.getElementById('lt-delete-btn').addEventListener('click', async () => {
                    const id = document.getElementById('lt-delete-btn').dataset.id;
                    if (!id) return;
                    if (!await App.notify.confirm('Delete this template?')) return;
                    try {
                        await this.api('delete_letter_template', { id });
                        this.showToast('Template deleted.', 'success');
                        // @ts-ignore
                        document.getElementById('lt-name').value = '';
                        // @ts-ignore
                        document.getElementById('lt-subject').value = '';
                        // @ts-ignore
                        document.getElementById('lt-sign-name').value = '';
                        // @ts-ignore
                        document.getElementById('lt-sign-title').value = '';
                        // @ts-ignore
                        const ed = tinymce.get('letter-body-editor');
                        if (ed) ed.setContent('');
                        document.getElementById('lt-delete-btn').style.display = 'none';
                        await loadTemplates();
                    } catch (e) { this.showToast(e.message || 'Delete failed.', 'danger'); }
                });

                // Generate bulk letters
                document.getElementById('lt-generate-btn').addEventListener('click', async () => {
                    // @ts-ignore
                    const ed = tinymce.get('letter-body-editor');
                    const body = ed ? ed.getContent() : '';
                    if (!body.trim()) { this.showToast('Letter body is empty.', 'warning'); return; }

                    const modal = new bootstrap.Modal(document.getElementById('lt-generate-modal'));
                    document.getElementById('lt-gen-status').classList.remove('d-none');
                    document.getElementById('lt-gen-result').classList.add('d-none');
                    modal.show();

                    // @ts-ignore
                    const ltFilter = document.getElementById('lt-filter').value;
                    const ltBlocks = ltFilter === 'by_block'
                        // @ts-ignore
                        ? [...document.querySelectorAll('#lt-blocks .lt-blk-chk:checked')].map(c => c.value)
                        : [];
                    const ltPropertyIds = ltFilter === 'custom' ? [...ltSelectedIds] : [];
                    if (ltFilter === 'by_block' && ltBlocks.length === 0) {
                        bootstrap.Modal.getInstance(document.getElementById('lt-generate-modal'))?.hide();
                        this.showToast('Please select at least one block.', 'warning'); return;
                    }
                    if (ltFilter === 'custom' && ltPropertyIds.length === 0) {
                        bootstrap.Modal.getInstance(document.getElementById('lt-generate-modal'))?.hide();
                        this.showToast('Please select at least one homeowner.', 'warning'); return;
                    }
                    const payload = {
                        body,
                        // @ts-ignore
                        subject: document.getElementById('lt-subject').value.trim(),
                        // @ts-ignore
                        sign_name: document.getElementById('lt-sign-name').value.trim(),
                        // @ts-ignore
                        sign_title: document.getElementById('lt-sign-title').value.trim(),
                        // @ts-ignore
                        letter_date: document.getElementById('lt-date').value || '',
                        filter: ltFilter,
                        blocks: ltBlocks,
                        property_ids: ltPropertyIds,
                    };

                    // Attendance sheet attachment
                    // @ts-ignore
                    if (document.getElementById('lt-attach-attendance').checked) {
                        // @ts-ignore
                        const attFilter = document.getElementById('lt-att-filter').value;
                        // Build columns from sorted list order (respects drag-and-drop)
                        let cols = [...document.querySelectorAll('#lt-col-sortable .lt-col-item')].reduce((arr, li) => {
                            const cb = li.querySelector('.lt-att-col');
                            // @ts-ignore
                            if (cb && cb.checked) arr.push(cb.value);
                            return arr;
                        }, []);
                        // Replace 'voting' with voting style if checked
                        if (cols.includes('voting')) {
                            // @ts-ignore
                            const votingStyle = document.querySelector('input[name="ltVotingStyle"]:checked')?.value || 'yesno';
                            cols = cols.map(c => c === 'voting' ? (votingStyle === 'yesno' ? 'voting_yesno' : 'voting') : c);
                        }
                        payload.attach_attendance = true;
                        payload.attendance = {
                            // @ts-ignore
                            title: document.getElementById('lt-att-title').value.trim() || 'Homeowners List',
                            filter: attFilter === 'same' ? ltFilter : attFilter,
                            // @ts-ignore
                            orientation: document.getElementById('lt-att-orientation').value,
                            columns: cols,
                            // Pass same blocks/property_ids if "same as letter" and letter uses block/custom
                            blocks: attFilter === 'same' ? ltBlocks : [],
                            property_ids: attFilter === 'same' ? ltPropertyIds : [],
                        };
                    }

                    try {
                        const resp = await fetch('php/api.php?action=generate_bulk_letters', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Authorization': 'Bearer ' + this.token,
                                'X-CSRF-TOKEN': this.user?.csrf_token || ''
                            },
                            body: JSON.stringify(payload)
                        });

                        if (!resp.ok) {
                            let errMsg = 'PDF generation failed.';
                            try { const j = await resp.json(); errMsg = j.message || errMsg; } catch(e) {}
                            throw new Error(errMsg);
                        }

                        const contentType = resp.headers.get('Content-Type') || '';
                        if (contentType.includes('application/pdf')) {
                            const blob = await resp.blob();
                            const url = URL.createObjectURL(blob);
                            document.getElementById('lt-gen-status').classList.add('d-none');
                            document.getElementById('lt-gen-result').classList.remove('d-none');
                            document.getElementById('lt-gen-result').innerHTML = `
                                <div class="text-success mb-3"><i class="bi bi-check-circle" style="font-size:2.5rem"></i></div>
                                <p class="fw-bold">PDF Generated Successfully!</p>
                                <div class="d-flex gap-2 justify-content-center">
                                    <a href="${url}" target="_blank" rel="noopener" class="btn btn-primary btn-sm"><i class="bi bi-eye me-1"></i>View PDF</a>
                                    <a href="${url}" download="BulkLetters_${new Date().toISOString().slice(0,10)}.pdf" class="btn btn-outline-primary btn-sm"><i class="bi bi-download me-1"></i>Download</a>
                                </div>`;
                        } else {
                            const j = await resp.json();
                            throw new Error(j.message || 'Unexpected response.');
                        }
                    } catch (e) {
                        document.getElementById('lt-gen-status').classList.add('d-none');
                        document.getElementById('lt-gen-result').classList.remove('d-none');
                        document.getElementById('lt-gen-result').innerHTML = `
                            <div class="text-danger mb-2"><i class="bi bi-x-circle" style="font-size:2rem"></i></div>
                            <p class="text-danger">${this.sanitizeHTML(e.message)}</p>`;
                    }
                });
};
