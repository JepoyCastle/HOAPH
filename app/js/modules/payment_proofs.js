// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Portal payment-proof review queue.
 */
App.renderPaymentProofsPage = async function (container) {
                if (!this.isModuleEnabled('payment_proofs')) return this.renderModuleDisabled(container, 'payment_proofs');
                if (!this.hasAccess('payment_proofs')) return this.renderAccessDenied(container);

                let allProofs = [];
                let filterStatus = 'all';

                const formatDate = (str) => {
                    if (!str) return '\u2014';
                    const d = new Date(str);
                    return isNaN(d.getTime()) ? str : d.toLocaleString('en-PH', {
                        month:'short', day:'numeric', year:'numeric',
                        hour:'numeric', minute:'2-digit', hour12:true,
                        timeZone: 'Asia/Manila'
                    });
                };

                const statusBadge = (s) => {
                    const sl = (s||'Pending').toLowerCase();
                    if (sl === 'recorded') return '<span class="badge bg-primary"><i class="bi bi-check2-all"></i> Recorded</span>';
                    if (sl === 'verified') return '<span class="badge bg-success"><i class="bi bi-check-circle"></i> Verified</span>';
                    if (sl === 'rejected') return '<span class="badge bg-danger"><i class="bi bi-x-circle"></i> Rejected</span>';
                    return '<span class="badge bg-warning"><i class="bi bi-hourglass-split"></i> Pending</span>';
                };

                container.innerHTML = `
                <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
                    <h1 class="h3 mb-0"><i class="bi bi-camera-fill text-primary"></i> Payment Proofs</h1>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <a href="resources/billing-payments-guide.html#proofs" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                        <select class="form-select form-select-sm proof-status-filter" style="width:auto;">
                            <option value="all">All Statuses</option>
                            <option value="Pending" selected>Pending</option>
                            <option value="Verified">Verified</option>
                            <option value="Recorded">Recorded</option>
                            <option value="Rejected">Rejected</option>
                        </select>
                        <button class="btn btn-sm btn-outline-primary proof-refresh-btn"><i class="bi bi-arrow-clockwise"></i> Refresh</button>
                    </div>
                </div>
                <div id="proofs-grid" class="row g-3">
                    <div class="col-12 text-center py-5"><div class="spinner-border text-primary"></div><p class="mt-2 text-muted">Loading payment proofs...</p></div>
                </div>
                <!-- Review Modal -->
                <div class="modal fade" id="proofReviewModal" tabindex="-1">
                    <div class="modal-dialog modal-lg modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title"><i class="bi bi-camera-fill text-primary me-2"></i>Review Payment Proof</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body" id="proofReviewBody"></div>
                            <div class="modal-footer" id="proofReviewFooter"></div>
                        </div>
                    </div>
                </div>
                <!-- Record Payment Modal -->
                <div class="modal fade" id="proofRecordPaymentModal" tabindex="-1">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title"><i class="bi bi-cash-coin text-success me-2"></i>Record Payment</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="alert alert-info small mb-3"><i class="bi bi-info-circle me-1"></i>Auto-filled from verified proof. Adjust if needed, then confirm.</div>
                                <input type="hidden" id="rp-property-id">
                                <input type="hidden" id="rp-proof-id">
                                <div class="mb-2">
                                    <label class="form-label fw-semibold small">Property</label>
                                    <input type="text" class="form-control form-control-sm" id="rp-property-label" readonly>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label fw-semibold small">Amount</label>
                                        <input type="number" class="form-control form-control-sm" id="rp-amount" step="0.01" min="1" required>
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label fw-semibold small">Payment Date</label>
                                        <input type="date" class="form-control form-control-sm" id="rp-date">
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <label class="form-label fw-semibold small">OR Number <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control form-control-sm" id="rp-or-number" required placeholder="Official Receipt #">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label fw-semibold small">Payment Method</label>
                                        <select class="form-select form-select-sm" id="rp-method">
                                            <option value="GCash">GCash</option>
                                            <option value="Bank Transfer">Bank Transfer</option>
                                            <option value="Maya">Maya</option>
                                            <option value="Cash">Cash</option>
                                            <option value="Check">Check</option>
                                            <option value="Other">Other</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label fw-semibold small">Reference Number</label>
                                    <input type="text" class="form-control form-control-sm" id="rp-reference" placeholder="Transaction/Ref #">
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" id="rp-pay-dues" checked>
                                    <label class="form-check-label small" for="rp-pay-dues">Apply to Monthly Dues</label>
                                </div>
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" id="rp-send-email">
                                    <label class="form-check-label small" for="rp-send-email">Send confirmation email to homeowner</label>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-success" id="rp-confirm-btn"><i class="bi bi-check-lg"></i> Confirm & Record</button>
                            </div>
                        </div>
                    </div>
                </div>`;

                filterStatus = 'Pending'; // default to Pending

                const renderGrid = () => {
                    const grid = document.getElementById('proofs-grid');
                    if (!grid) return;
                    let filtered = allProofs;
                    if (filterStatus !== 'all') {
                        filtered = allProofs.filter(p => (p.status||'Pending').toLowerCase() === filterStatus.toLowerCase());
                    }
                    if (filtered.length === 0) {
                        grid.innerHTML = `<div class="col-12 text-center py-5 text-muted">
                            <i class="bi bi-camera" style="font-size:3rem;opacity:.2"></i>
                            <p class="mt-2 fw-semibold">No ${filterStatus !== 'all' ? filterStatus.toLowerCase() : ''} payment proofs found</p>
                        </div>`;
                        return;
                    }
                    grid.innerHTML = filtered.map(p => {
                        const propLabel = p.property_label || `Property #${p.property_id}`;
                        const owner = p.owner_name || p.username || 'Unknown';
                        const amount = p.amount ? '\u20B1' + parseFloat(p.amount).toLocaleString('en-PH', {minimumFractionDigits:2}) : '\u2014';
                        return `<div class="col-md-6 col-lg-4">
                            <div class="card h-100 shadow-sm proof-card" data-proof-id="${this.sanitizeHTML(p.id)}" style="cursor:pointer;">
                                <div class="position-relative">
                                    ${p.image_url
                                        ? `<img src="${this.sanitizeHTML(p.image_url)}" class="card-img-top" style="height:200px;object-fit:cover;" alt="Proof" onerror="this.style.display='none';this.nextElementSibling.style.display='flex';">
                                           <div class="d-none align-items-center justify-content-center bg-light" style="height:200px;"><i class="bi bi-image text-muted" style="font-size:3rem;"></i></div>`
                                        : `<div class="d-flex align-items-center justify-content-center bg-light" style="height:200px;"><i class="bi bi-image text-muted" style="font-size:3rem;"></i></div>`}
                                    <div class="position-absolute top-0 end-0 m-2">${statusBadge(p.status)}</div>
                                </div>
                                <div class="card-body py-3">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <h6 class="card-title mb-0 fw-bold">${amount}</h6>
                                    </div>
                                    <p class="card-text text-muted mb-1" style="font-size:.8rem;">
                                        <i class="bi bi-house-door"></i> ${this.sanitizeHTML(propLabel)} \u2014 ${this.sanitizeHTML(owner)}
                                    </p>
                                    ${p.reference_no ? `<p class="card-text mb-1" style="font-size:.75rem;"><i class="bi bi-hash"></i> Ref: ${this.sanitizeHTML(p.reference_no)}</p>` : ''}
                                    ${p.notes ? `<p class="card-text text-muted mb-1" style="font-size:.75rem;"><i class="bi bi-chat-left-text"></i> ${this.sanitizeHTML(p.notes)}</p>` : ''}
                                    <p class="card-text" style="font-size:.7rem;color:#999;"><i class="bi bi-clock"></i> ${formatDate(p.submitted_at)}</p>
                                    ${p.payment_method ? `<p class="card-text mb-1" style="font-size:.75rem;"><i class="bi bi-credit-card"></i> ${this.sanitizeHTML(p.payment_method)}</p>` : ''}
                                    ${p.review_note ? `<p class="card-text mt-1" style="font-size:.75rem;"><i class="bi bi-chat-square-text text-primary"></i> <em>${this.sanitizeHTML(p.review_note)}</em></p>` : ''}
                                </div>
                                ${this.hasAccess('payment_proofs_edit') && (p.status||'Pending') === 'Pending' ? `
                                <div class="card-footer bg-transparent border-top pt-2 pb-2 d-flex gap-2">
                                    <button class="btn btn-sm btn-success flex-fill proof-quick-action" data-id="${this.sanitizeHTML(p.id)}" data-action="Verified"><i class="bi bi-check-circle"></i> Verify</button>
                                    <button class="btn btn-sm btn-danger flex-fill proof-quick-action" data-id="${this.sanitizeHTML(p.id)}" data-action="Rejected"><i class="bi bi-x-circle"></i> Reject</button>
                                    <button class="btn btn-sm btn-outline-secondary proof-card-review" data-proof-id="${this.sanitizeHTML(p.id)}" title="Full review"><i class="bi bi-pencil-square"></i></button>
                                    ${this.user.role==='superadmin'?`<button class="btn btn-sm btn-outline-danger proof-delete-btn" data-id="${this.sanitizeHTML(p.id)}" title="Delete"><i class="bi bi-trash"></i></button>`:''}
                                </div>` : (p.status !== 'Pending' ? `
                                <div class="card-footer bg-transparent border-top pt-2 pb-2 d-flex gap-2 justify-content-center">
                                    <button class="btn btn-sm btn-outline-primary proof-card-review" data-proof-id="${this.sanitizeHTML(p.id)}"><i class="bi bi-eye"></i> View</button>
                                    ${(p.status||'') === 'Verified' && p.status !== 'Recorded' && this.isModuleEnabled('payments') ? `<button class="btn btn-sm btn-success proof-record-payment" data-proof-id="${this.sanitizeHTML(p.id)}"><i class="bi bi-cash-coin"></i> Record Payment</button>` : ''}
                                    ${this.user.role==='superadmin'?`<button class="btn btn-sm btn-outline-danger proof-delete-btn" data-id="${this.sanitizeHTML(p.id)}" title="Delete"><i class="bi bi-trash"></i></button>`:''}
                                </div>` : (this.user.role==='superadmin'?`
                                <div class="card-footer bg-transparent border-top pt-2 pb-2 d-flex gap-2 justify-content-center">
                                    <button class="btn btn-sm btn-outline-danger proof-delete-btn" data-id="${this.sanitizeHTML(p.id)}" title="Delete"><i class="bi bi-trash"></i> Delete</button>
                                </div>`:''))}
                            </div>
                        </div>`;
                    }).join('');

                    // Quick Verify/Reject buttons
                    grid.querySelectorAll('.proof-quick-action').forEach(btn => {
                        btn.addEventListener('click', async (e) => {
                            e.stopPropagation();
                            // @ts-ignore
                            const proofId = btn.dataset.id;
                            // @ts-ignore
                            const action = btn.dataset.action;
                            const label = action === 'Verified' ? 'verify' : 'reject';
                            if (!await App.notify.confirm(`Are you sure you want to ${label} this payment proof?`)) return;
                            // @ts-ignore
                            btn.disabled = true;
                            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                            try {
                                const res = await this.api('update_payment_proof', { proof_id: proofId, status: action, review_note: '' });
                                if (res?.status === 'success') {
                                    this.showNotification(res.message, 'success');
                                    await loadProofs();
                                } else {
                                    this.showNotification(res?.message || 'Update failed.', 'danger');
                                }
                            } catch(err) { this.showNotification('Error: ' + (err.message||err), 'danger'); }
                        });
                    });

                    // Review/View details button and card click
                    grid.querySelectorAll('.proof-card-review').forEach(btn => {
                        btn.addEventListener('click', (e) => {
                            e.stopPropagation();
                            // @ts-ignore
                            const pId = btn.dataset.proofId;
                            const proof = allProofs.find(p => String(p.id) === String(pId));
                            if (proof) openReviewModal(proof);
                        });
                    });
                    grid.querySelectorAll('.proof-card').forEach(card => {
                        card.addEventListener('click', () => {
                            // @ts-ignore
                            const pId = card.dataset.proofId;
                            const proof = allProofs.find(p => String(p.id) === String(pId));
                            if (proof) openReviewModal(proof);
                        });
                    });

                    // Record Payment buttons
                    grid.querySelectorAll('.proof-record-payment').forEach(btn => {
                        btn.addEventListener('click', (e) => {
                            e.stopPropagation();
                            // @ts-ignore
                            const pId = btn.dataset.proofId;
                            const proof = allProofs.find(p => String(p.id) === String(pId));
                            if (proof) openRecordPaymentModal(proof);
                        });
                    });

                    // Delete buttons (superadmin only)
                    grid.querySelectorAll('.proof-delete-btn').forEach(btn => {
                        btn.addEventListener('click', async (e) => {
                            e.stopPropagation();
                            // @ts-ignore
                            const proofId = btn.dataset.id;
                            if (!await App.notify.confirm('Are you sure you want to permanently delete this payment proof? This cannot be undone.')) return;
                            // @ts-ignore
                            btn.disabled = true;
                            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
                            try {
                                const res = await this.api('delete_payment_proof', { proof_id: proofId });
                                if (res?.status === 'success') {
                                    this.showNotification(res.message, 'success');
                                    await loadProofs();
                                } else {
                                    this.showNotification(res?.message || 'Delete failed.', 'danger');
                                }
                            } catch(err) { this.showNotification('Error: ' + (err.message||err), 'danger'); }
                        });
                    });
                };

                const openReviewModal = (proof) => {
                    const body = document.getElementById('proofReviewBody');
                    const footer = document.getElementById('proofReviewFooter');
                    if (!body || !footer) return;

                    const propLabel = proof.property_label || `Property #${proof.property_id}`;
                    const owner = proof.owner_name || proof.username || 'Unknown';
                    const amount = proof.amount ? '\u20B1' + parseFloat(proof.amount).toLocaleString('en-PH', {minimumFractionDigits:2}) : '\u2014';

                    body.innerHTML = `
                        <div class="row g-3">
                            <div class="col-md-6">
                                ${proof.image_url
                                    ? `<a href="${this.sanitizeHTML(proof.image_url)}" target="_blank" rel="noopener">
                                         <img src="${this.sanitizeHTML(proof.image_url)}" class="img-fluid rounded shadow-sm" style="max-height:400px;width:100%;object-fit:contain;" alt="Payment Proof">
                                       </a>
                                       <p class="text-center mt-2"><a href="${this.sanitizeHTML(proof.image_url)}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-up-right"></i> Open Full Image</a></p>`
                                    : `<div class="d-flex align-items-center justify-content-center bg-light rounded" style="height:300px;"><i class="bi bi-image text-muted" style="font-size:4rem;"></i></div>`}
                            </div>
                            <div class="col-md-6">
                                <table class="table table-sm">
                                    <tr><th scope="col" style="width:35%">Property</th><td>${this.sanitizeHTML(propLabel)}</td></tr>
                                    <tr><th scope="col">Owner</th><td>${this.sanitizeHTML(owner)}</td></tr>
                                    <tr><th scope="col">Username</th><td>${this.sanitizeHTML(proof.username || '\u2014')}</td></tr>
                                    <tr><th scope="col">Amount</th><td class="fw-bold">${amount}</td></tr>
                                    <tr><th scope="col">Reference #</th><td>${this.sanitizeHTML(proof.reference_no || '\u2014')}</td></tr>
                                    <tr><th scope="col">Notes</th><td>${this.sanitizeHTML(proof.notes || '\u2014')}</td></tr>
                                    <tr><th scope="col">Status</th><td>${statusBadge(proof.status)}</td></tr>
                                    <tr><th scope="col">Submitted</th><td>${formatDate(proof.submitted_at)}</td></tr>
                                    ${proof.reviewed_at ? `<tr><th scope="col">Reviewed</th><td>${formatDate(proof.reviewed_at)}</td></tr>` : ''}
                                    ${proof.review_note ? `<tr><th scope="col">Review Note</th><td><em>${this.sanitizeHTML(proof.review_note)}</em></td></tr>` : ''}
                                </table>
                                ${this.hasAccess('payment_proofs_edit') ? `
                                <hr>
                                <h6 class="fw-bold mb-2"><i class="bi bi-pencil-square"></i> Update Status</h6>
                                <div class="mb-2">
                                    <select class="form-select form-select-sm" id="proof-new-status">
                                        <option value="Pending" ${proof.status==='Pending'?'selected':''}>Pending</option>
                                        <option value="Verified" ${proof.status==='Verified'?'selected':''}>Verified</option>
                                        <option value="Recorded" ${proof.status==='Recorded'?'selected':''}>Recorded</option>
                                        <option value="Rejected" ${proof.status==='Rejected'?'selected':''}>Rejected</option>
                                    </select>
                                </div>
                                <div class="mb-2">
                                    <textarea class="form-control form-control-sm" id="proof-review-note" rows="2" placeholder="Add a review note (optional)...">${this.sanitizeHTML(proof.review_note || '')}</textarea>
                                </div>` : ''}
                            </div>
                        </div>`;

                    if (this.hasAccess('payment_proofs_edit')) {
                        footer.innerHTML = `
                            ${this.user.role==='superadmin'?`<button type="button" class="btn btn-outline-danger me-auto" id="proof-modal-delete-btn"><i class="bi bi-trash"></i> Delete</button>`:''}
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            ${proof.status === 'Verified' && this.isModuleEnabled('payments') ? `<button type="button" class="btn btn-success" id="proof-record-payment-btn"><i class="bi bi-cash-coin"></i> Record Payment</button>` : ''}
                            <button type="button" class="btn btn-primary" id="proof-save-btn"><i class="bi bi-check-lg"></i> Save Review</button>`;

                        document.getElementById('proof-modal-delete-btn')?.addEventListener('click', async () => {
                            if (!await App.notify.confirm('Permanently delete this payment proof?')) return;
                            const btn = document.getElementById('proof-modal-delete-btn');
                            // @ts-ignore
                            btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Deleting...';
                            try {
                                const res = await this.api('delete_payment_proof', { proof_id: proof.id });
                                if (res?.status === 'success') {
                                    bootstrap.Modal.getInstance(document.getElementById('proofReviewModal')).hide();
                                    this.showNotification(res.message, 'success');
                                    await loadProofs();
                                } else { App.notify.error(res?.message || 'Delete failed.'); }
                            } catch(e) { App.notify.error('Error: ' + (e.message||e)); }
                            // @ts-ignore
                            btn.disabled = false; btn.innerHTML = '<i class="bi bi-trash"></i> Delete';
                        });

                        document.getElementById('proof-record-payment-btn')?.addEventListener('click', () => {
                            openRecordPaymentModal(proof);
                        });

                        document.getElementById('proof-save-btn').addEventListener('click', async () => {
                            // @ts-ignore
                            const newStatus = document.getElementById('proof-new-status').value;
                            // @ts-ignore
                            const reviewNote = document.getElementById('proof-review-note').value.trim();
                            const btn = document.getElementById('proof-save-btn');
                            // @ts-ignore
                            btn.disabled = true;
                            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
                            try {
                                const res = await this.api('update_payment_proof', { proof_id: proof.id, status: newStatus, review_note: reviewNote });
                                if (res && res.status === 'success') {
                                    proof.status = newStatus;
                                    proof.review_note = reviewNote;
                                    proof.reviewed_at = new Date().toISOString();
                                    bootstrap.Modal.getInstance(document.getElementById('proofReviewModal')).hide();
                                    renderGrid();
                                    this.showNotification(res.message || 'Proof updated.', 'success');
                                } else {
                                    App.notify.error(res?.message || 'Update failed.');
                                }
                            } catch(e) { App.notify.error('Error: ' + (e.message||e)); }
                            // @ts-ignore
                            btn.disabled = false;
                            btn.innerHTML = '<i class="bi bi-check-lg"></i> Save Review';
                        });
                    } else {
                        footer.innerHTML = '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>';
                    }

                    new bootstrap.Modal(document.getElementById('proofReviewModal')).show();
                };

                const openRecordPaymentModal = (proof) => {
                    // Close review modal if open
                    const reviewModal = bootstrap.Modal.getInstance(document.getElementById('proofReviewModal'));
                    if (reviewModal) reviewModal.hide();

                    const today = new Date().toISOString().split('T')[0];
                    // @ts-ignore
                    document.getElementById('rp-proof-id').value = proof.id;
                    // @ts-ignore
                    document.getElementById('rp-property-id').value = proof.property_id;
                    // @ts-ignore
                    document.getElementById('rp-property-label').value = (proof.property_label || 'Property #' + proof.property_id) + ' — ' + (proof.owner_name || proof.username || '');
                    // @ts-ignore
                    document.getElementById('rp-amount').value = parseFloat(proof.amount || 0).toFixed(2);
                    // @ts-ignore
                    document.getElementById('rp-date').value = today;
                    // @ts-ignore
                    document.getElementById('rp-or-number').value = '';
                    // @ts-ignore
                    document.getElementById('rp-reference').value = proof.reference_no || '';
                    // @ts-ignore
                    document.getElementById('rp-pay-dues').checked = true;
                    // @ts-ignore
                    document.getElementById('rp-send-email').checked = false;

                    // Pre-select payment method
                    const methodSelect = document.getElementById('rp-method');
                    const proofMethod = (proof.payment_method || '').trim();
                    let matched = false;
                    // @ts-ignore
                    for (let opt of methodSelect.options) {
                        if (opt.value.toLowerCase() === proofMethod.toLowerCase()) { opt.selected = true; matched = true; break; }
                    }
                    // @ts-ignore
                    if (!matched) methodSelect.value = 'GCash';

                    // Remove old listener and add new
                    const confirmBtn = document.getElementById('rp-confirm-btn');
                    const newBtn = confirmBtn.cloneNode(true);
                    confirmBtn.parentNode.replaceChild(newBtn, confirmBtn);

                    newBtn.addEventListener('click', async () => {
                        // @ts-ignore
                        const orNumber = document.getElementById('rp-or-number').value.trim();
                        if (!orNumber) { App.notify.warning('Please enter an OR Number.'); return; }
                        // @ts-ignore
                        newBtn.disabled = true;
                        // @ts-ignore
                        newBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Recording...';
                        try {
                            const payload = {
                                // @ts-ignore
                                property_id: parseInt(document.getElementById('rp-property-id').value),
                                // @ts-ignore
                                payment_amount: parseFloat(document.getElementById('rp-amount').value),
                                // @ts-ignore
                                payment_date: document.getElementById('rp-date').value,
                                or_number: orNumber,
                                // @ts-ignore
                                payment_method: document.getElementById('rp-method').value,
                                // @ts-ignore
                                reference_number: document.getElementById('rp-reference').value.trim(),
                                // @ts-ignore
                                pay_dues: document.getElementById('rp-pay-dues').checked,
                                // @ts-ignore
                                send_email: document.getElementById('rp-send-email').checked
                            };
                            const res = await this.api('process_payment', payload);
                            if (res?.status === 'success') {
                                // Mark the proof as Recorded
                                // @ts-ignore
                                const proofId = document.getElementById('rp-proof-id').value;
                                if (proofId) {
                                    try { await this.api('update_payment_proof', { proof_id: parseInt(proofId), status: 'Recorded', review_note: `Payment recorded — OR# ${orNumber}` }); } catch(e) { console.warn('Failed to update proof status:', e); }
                                }
                                bootstrap.Modal.getInstance(document.getElementById('proofRecordPaymentModal')).hide();
                                this.showNotification('Payment recorded successfully!', 'success');
                                await loadProofs();
                            } else {
                                App.notify.error(res?.message || 'Payment recording failed.');
                            }
                        } catch(e) { App.notify.error('Error: ' + (e.message||e)); }
                        // @ts-ignore
                        newBtn.disabled = false;
                        // @ts-ignore
                        newBtn.innerHTML = '<i class="bi bi-check-lg"></i> Confirm & Record';
                    });

                    setTimeout(() => {
                        new bootstrap.Modal(document.getElementById('proofRecordPaymentModal')).show();
                    }, 300);
                };

                const loadProofs = async () => {
                    try {
                        const res = await this.api('get_payment_proofs', {}, 'GET');
                        if (res && res.data) {
                            allProofs = res.data;
                            renderGrid();
                        }
                    } catch(e) {
                        document.getElementById('proofs-grid').innerHTML = `<div class="col-12"><div class="alert alert-danger">Failed to load proofs: ${e.message||e}</div></div>`;
                    }
                };

                container.querySelector('.proof-status-filter').addEventListener('change', (e) => {
                    filterStatus = e.target.value;
                    renderGrid();
                });
                container.querySelector('.proof-refresh-btn').addEventListener('click', loadProofs);

                await loadProofs();
            };
