// Extracted from app.js on 2026-09-14. Do not re-merge.
/**
 * Properties cluster: list/details, overview modal, import, SOA/delinquent letters,
 * arrears, bulk edit/SOA, export, add/edit modals, smart sort.
 */

App.showSoaForProperty = async function (propertyId) {
                const propResult = await this.api('get_property_details', { id: propertyId }, 'GET', false);
                const email = propResult ? propResult.data.property.email : null;
                const block = propResult?.data?.property?.block || '';
                const lot = propResult?.data?.property?.lot || '';
                const pdfUrl = `${this.apiBaseUrl}?action=generate_soa_pdf&id=${propertyId}`;
                this.renderModal({
                    id: 'soa-modal',
                    title: 'Statement of Account',
                    body: this._pdfViewerBody(pdfUrl),
                    footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                             <button type="button" class="btn btn-success" id="send-soa-email-btn" data-id="${propertyId}" data-block="${this.sanitizeHTML(block)}" data-lot="${this.sanitizeHTML(lot)}" ${!email ? 'disabled title="No email on file"' : ''}>Send Email</button>
                             <a href="${this.apiBaseUrl}?action=generate_soa_pdf&id=${propertyId}&download=true" class="btn btn-primary" target="_blank" rel="noopener">Print / Download</a>`
                });
            };

App.showDelinquentLetterModal = async function (propertyId) {
                const propResult = await this.api('get_property_details', { id: propertyId }, 'GET', false);
                const email = propResult ? propResult.data.property.email : null;
                const block = propResult?.data?.property?.block || '';
                const lot = propResult?.data?.property?.lot || '';
                const pdfUrl = `${this.apiBaseUrl}?action=generate_delinquent_letter_pdf&id=${propertyId}`;
                this.renderModal({
                    id: 'delinquent-letter-modal',
                    title: 'Notice of Delinquency',
                    body: this._pdfViewerBody(pdfUrl),
                    footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                             <button type="button" class="btn btn-success" id="send-delinquent-email-btn" data-id="${propertyId}" data-block="${this.sanitizeHTML(block)}" data-lot="${this.sanitizeHTML(lot)}" ${!email ? 'disabled title="No email on file"' : ''}>Send Email</button>
                             <a href="${this.apiBaseUrl}?action=generate_delinquent_letter_pdf&id=${propertyId}&download=true" class="btn btn-primary" target="_blank" rel="noopener">Print / Download</a>`
                });
            };

App.handleSaveProperty = async function (e) {
				e.preventDefault();
				const form = e.target;
				const formData = new FormData(form);
				const payload = Object.fromEntries(formData.entries());
				
				payload.is_pasalo = form.elements['is_pasalo'].checked;
				payload.acquired_by_developer = form.elements['acquired_by_developer']?.checked || false;
				// Superadmin checkboxes (not included in FormData when unchecked)
				if (form.elements['sms_notifications']) payload.sms_notifications = form.elements['sms_notifications'].checked;
				if (form.elements['membership_fee_paid']) payload.membership_fee_paid = form.elements['membership_fee_paid'].checked;

				const result = await this.api('save_property', payload, 'POST');
				if (result) {
					this.hideModalAndRefresh('edit-property-modal', result.message, 'properties');
				}
			};

App.showPropertyOverviewModal = async function (propId) {
				let p = this.propertiesState?.allData?.find(x => String(x.id) === String(propId));
				if (!p) {
					// Properties data not loaded — fetch individual property
					const res = await this.api('get_property_details', { id: propId }, 'GET');
					if (res?.status === 'success' && res.data) {
						const d = res.data;
						// Flatten nested structure to match propertiesState shape
						p = {
							...d.property,
							total_arrears: d.total_arrears || 0,
							advance_payment: d.advance_credit || 0,
							first_name: d.property?.first_name || d.owner_first_name || '',
							last_name: d.property?.last_name || d.owner_last_name || '',
						};
					} else {
						this.showToast('Could not load property details', 'danger');
						return;
					}
				}

				const ownerName = `${this.sanitizeHTML(p.first_name || '')} ${this.sanitizeHTML(p.last_name || '')}`.trim() || 'N/A';
				const blockLot = this.formatBlockLot(p.block, p.lot);
				// G2: unified standing pill — auto-derives from string or property row.
				const standingPillHtml = App.renderStandingPill(p);
				const statusColor = App.getLookupBadgeColor('property_status', p.status);
				const unpaidMonths = p.unpaid_arrear_months || 0;
				const canEdit = this.hasAccess('properties_edit');

				// Remove any existing modal
				document.getElementById('property-overview-modal')?.remove();

				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="property-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered modal-lg">
						<div class="modal-content">
							<div class="modal-header bg-primary bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-house-door me-2"></i>${blockLot}</h5>
									<small class="text-muted">${ownerName}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<!-- Status Strip -->
								<div class="row g-2 mb-3">
									<div class="col-4 text-center">
										<div class="text-muted small">Status</div>
										<span class="badge bg-${statusColor}">${p.status || 'N/A'}</span>
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Standing</div>
										${standingPillHtml}
										${unpaidMonths > 0 ? `<div class="text-danger small">${unpaidMonths} mo. unpaid</div>` : ''}
									</div>
									<div class="col-4 text-center">
										<div class="text-muted small">Pasalo</div>
										<span class="badge ${Number(p.is_pasalo) === 1 ? 'bg-warning' : 'bg-secondary bg-opacity-25 text-dark'}">${Number(p.is_pasalo) === 1 ? 'Yes' : 'No'}</span>
									</div>
								</div>

								<!-- Financial Summary -->
								<div class="row g-2 mb-3">
									<div class="col-6">
										<div class="card ${p.total_arrears > 0 ? 'border-danger' : 'border-success'} border-opacity-50 h-100">
											<div class="card-body py-2 px-3 text-center">
												<div class="text-muted small">Outstanding Balance</div>
												<div class="fs-5 fw-bold ${p.total_arrears > 0 ? 'text-danger' : 'text-success'}">${this.formatCurrency(p.total_arrears || 0)}</div>
											</div>
										</div>
									</div>
									<div class="col-6">
										<div class="card border-info border-opacity-50 h-100">
											<div class="card-body py-2 px-3 text-center">
												<div class="text-muted small">Advance Payment</div>
												<div class="fs-5 fw-bold text-info">${this.formatCurrency(p.advance_payment || 0)}</div>
											</div>
										</div>
									</div>
								</div>

								<!-- Property Details -->
								<table class="table table-sm table-borderless mb-3">
									<tbody>
										<tr><td class="text-muted" style="width:40%" title="House model / design">Model</td><td>${this.sanitizeHTML(p.model || 'N/A')}</td></tr>
										<tr><td class="text-muted" title="Total lot area in square meters">Lot Area</td><td>${p.lot_area ? p.lot_area + ' sqm' : 'N/A'}</td></tr>
										<tr><td class="text-muted" title="Date the buyer accepted the property">Acceptance Date</td><td>${p.buyers_acceptance_date || 'N/A'}</td></tr>
										<tr><td class="text-muted" title="Date the owner moved into the property">Move-in Date</td><td>${p.move_in_date || 'N/A'}</td></tr>
										${p.email ? `<tr><td class="text-muted">Email</td><td>${this.sanitizeHTML(p.email)}</td></tr>` : ''}
										${p.phone ? `<tr><td class="text-muted">Phone</td><td>${this.sanitizeHTML(p.phone)}</td></tr>` : ''}
										${Number(p.is_pasalo) === 1 && p.assumed_by_name ? `<tr><td class="text-muted">Assumed By</td><td>${this.sanitizeHTML(p.assumed_by_name)}</td></tr>` : ''}
									</tbody>
								</table>

								<!-- Payment History, Arrears, Payment Terms, Tenant, Vehicles Tabs -->
								<ul class="nav nav-tabs nav-fill" role="tablist" style="font-size:0.8rem">
									${this.isModuleEnabled('payments') ? `<li class="nav-item"><a class="nav-link active" data-bs-toggle="tab" href="#prov-tab-payments" role="tab"><i class="bi bi-receipt me-1"></i>Payments</a></li>` : ''}
									<li class="nav-item"><a class="nav-link${this.isModuleEnabled('payments') ? '' : ' active'}" data-bs-toggle="tab" href="#prov-tab-arrears" role="tab"><i class="bi bi-journal-text me-1"></i>Arrears</a></li>
									<li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#prov-tab-terms" role="tab"><i class="bi bi-calendar-check me-1"></i>Terms</a></li>
									<li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#prov-tab-tenant" role="tab"><i class="bi bi-person-vcard me-1"></i>Tenant</a></li>
									<li class="nav-item"><a class="nav-link" data-bs-toggle="tab" href="#prov-tab-vehicles" role="tab"><i class="bi bi-car-front me-1"></i>Vehicles</a></li>
								</ul>
								<div class="tab-content border border-top-0 rounded-bottom">
									${this.isModuleEnabled('payments') ? `<div class="tab-pane fade show active p-2" id="prov-tab-payments" role="tabpanel">
										<div class="text-center py-3" id="prov-payments-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>` : ''}
									<div class="tab-pane fade${this.isModuleEnabled('payments') ? '' : ' show active'} p-2" id="prov-tab-arrears" role="tabpanel">
										<div class="text-center py-3" id="prov-arrears-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
									<div class="tab-pane fade p-2" id="prov-tab-terms" role="tabpanel">
										<div class="text-center py-3" id="prov-terms-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
									<div class="tab-pane fade p-2" id="prov-tab-tenant" role="tabpanel">
										<div class="text-center py-3" id="prov-tenant-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
									<div class="tab-pane fade p-2" id="prov-tab-vehicles" role="tabpanel">
										<div class="text-center py-3" id="prov-vehicles-loading"><span class="spinner-border spinner-border-sm me-2"></span>Loading...</div>
									</div>
								</div>
							</div>
							<div class="modal-footer border-0 justify-content-between">
								<button class="btn btn-info btn-sm" id="prov-view-btn"><i class="bi bi-eye me-1"></i>View Property</button>
								<div>
									${canEdit ? `<button class="btn btn-primary btn-sm me-1" id="prov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
									${this.hasAccess('pos') && this.isModuleEnabled('payments') ? `<button class="btn btn-outline-success btn-sm" id="prov-pos-btn"><i class="bi bi-credit-card me-1"></i>Record Payment</button>` : ''}
								</div>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('property-overview-modal'));
				document.getElementById('prov-view-btn')?.addEventListener('click', () => { bsModal.hide(); window.location.hash = `#/property/${p.id}`; });
				document.getElementById('prov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('properties', p.id); });
				document.getElementById('prov-pos-btn')?.addEventListener('click', () => { bsModal.hide(); window.location.hash = '#/pos'; });
				document.getElementById('property-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('property-overview-modal')?.remove(); });
				bsModal.show();

				// Fetch detailed data (payments + arrears ledger) asynchronously
				const detailsResult = await this.api('get_property_details', { id: propId }, 'GET', false);
				// Guard: modal may have been closed during fetch
				if (!document.getElementById('property-overview-modal')) return;

				if (detailsResult && detailsResult.data) {
					const { payments, arrears } = detailsResult.data;

					// Render payment history
					const paymentsPane = document.getElementById('prov-tab-payments');
					if (paymentsPane) {
						const payRows = payments.map(pay => {
							const rType = pay.receipt_type || (pay.payment_type?.includes('bond') ? 'AR' : 'OR');
							const rBadge = rType === 'AR' ? 'bg-info' : 'bg-success';
							return `<tr><td>${pay.payment_date}</td><td>${this.formatStatus(pay.payment_type)}</td><td><button type="button" class="btn btn-link btn-sm p-0 prop-receipt-btn" data-payment-id="${pay.id || ''}" data-bond="${rType === 'AR' ? '1' : '0'}" aria-label="Open ${rType === 'AR' ? 'bond ' : ''}receipt ${this.sanitizeHTML(String(pay.or_number || 'without a number'))}"><span class="badge ${rBadge} me-1" style="font-size:0.6rem" aria-hidden="true">${rType}</span>${this.sanitizeHTML(String(pay.or_number || '\u2014'))}</button></td><td class="text-end">${this.formatCurrency(pay.amount)}</td></tr>`;
						}).join('');
						paymentsPane.innerHTML = payments.length
							? `<div class="table-responsive" style="max-height:250px;overflow-y:auto"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col">Receipt #</th><th scope="col" class="text-end">Amount</th></tr></thead><tbody>${payRows}</tbody></table></div>`
							: '<div class="text-center text-muted py-3">No payments found.</div>';
						paymentsPane.querySelectorAll('.prop-receipt-btn').forEach((btn) => {
							btn.addEventListener('click', () => {
								if (!btn.dataset.paymentId) return;
								this.showPaymentReceiptModal(btn.dataset.paymentId, btn.dataset.bond === '1', false);
							});
						});
					}

					// Render arrears ledger
					const arrearsPane = document.getElementById('prov-tab-arrears');
					if (arrearsPane) {
						const arrRows = [...arrears]
							.sort((a, b) => (b.year * 100 + b.month) - (a.year * 100 + a.month))
							.map(a => {
								const sc = a.remaining_balance <= 0 ? 'success' : (a.amount_paid > 0 ? 'warning' : 'danger');
								const sl = a.remaining_balance <= 0 ? 'Paid' : (a.amount_paid > 0 ? 'Partial' : 'Unpaid');
								const typeBadge = a.type === 'penalty' ? ' <span class="badge bg-danger bg-opacity-75" style="font-size:0.6rem">Penalty</span>' : '';
								return `<tr><td>${a.period_label}${typeBadge}</td><td class="text-end">${this.formatCurrency(a.amount)}</td><td class="text-end">${this.formatCurrency(a.amount_paid)}</td><td class="text-end">${this.formatCurrency(a.remaining_balance)}</td><td><span class="badge bg-${sc}">${sl}</span></td></tr>`;
							}).join('');
						arrearsPane.innerHTML = arrears.length
							? `<div class="table-responsive" style="max-height:250px;overflow-y:auto"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Period</th><th scope="col" class="text-end">Billed</th><th scope="col" class="text-end">Paid</th><th scope="col" class="text-end">Balance</th><th scope="col">Status</th></tr></thead><tbody>${arrRows}</tbody></table></div>`
							: '<div class="text-center text-muted py-3">No arrears history.</div>';
					}

					// Render payment terms
					const termsPane = document.getElementById('prov-tab-terms');
					if (termsPane) {
						const ptResult = await this.api('get_payment_terms', { property_id: propId }, 'GET', false);
						if (!document.getElementById('property-overview-modal')) return;
						const terms = (ptResult && ptResult.data) ? ptResult.data : [];
						const termTypeMap = { quarterly: 'Quarterly', semi_annual: 'Semi-Annual', annual: 'Annual', custom: 'Custom' };
						const statusBadge = { active: 'bg-success', completed: 'bg-secondary', cancelled: 'bg-warning', defaulted: 'bg-danger' };
						const canManageTerms = this.hasAccess('properties_edit');
						const termRows = terms.map(t => {
							const tLabel = t.term_type === 'custom' ? `Custom (${t.custom_months} mo.)` : (termTypeMap[t.term_type] || t.term_type);
							return `<tr>
								<td><span class="badge ${statusBadge[t.status] || 'bg-dark'}">${t.status}</span></td>
								<td>${tLabel}</td>
								<td>${t.start_date || '\u2014'}</td>
								<td>${t.end_date || 'Ongoing'}</td>
								<td class="text-end">${t.amount_per_period ? this.formatCurrency(t.amount_per_period) : '\u2014'}</td>
								<td class="text-end">${canManageTerms ? `<button class="btn btn-sm btn-outline-primary prov-edit-term" aria-label="Edit payment term" title="Edit payment term" data-term-id="${t.id}"><i class="bi bi-pencil"></i></button> <button class="btn btn-sm btn-outline-danger prov-del-term" aria-label="Delete payment term" title="Delete payment term" data-term-id="${t.id}"><i class="bi bi-trash"></i></button>` : ''}</td>
							</tr>`;
						}).join('');
						termsPane.innerHTML = `
							${canManageTerms && terms.length === 0 ? `<div class="mb-2 text-end"><button class="btn btn-sm btn-primary" id="prov-add-term-btn"><i class="bi bi-plus-circle me-1"></i>Add Payment Term</button></div>` : ''}
							${terms.length ? `<div class="table-responsive" style="max-height:250px;overflow-y:auto"><table class="table table-sm table-hover mb-0">
								<thead><tr><th scope="col">Status</th><th scope="col">Type</th><th scope="col">Start</th><th scope="col">End</th><th scope="col" class="text-end">Amount/Period</th><th scope="col" class="text-end" style="width:90px">Actions</th></tr></thead>
								<tbody>${termRows}</tbody></table></div>`
							: '<div class="text-center text-muted py-3"><i class="bi bi-calendar-x fs-4 d-block mb-1"></i>No payment terms configured.</div>'}
							<div id="prov-term-reminder-history"></div>`;
						// Wire add/edit/delete
						termsPane.querySelector('#prov-add-term-btn')?.addEventListener('click', () => { this._showPaymentTermModal(propId, null); });
						// @ts-ignore
						termsPane.querySelectorAll('.prov-edit-term').forEach(btn => btn.addEventListener('click', () => { const t = terms.find(x => String(x.id) === String(btn.dataset.termId)); if (t) this._showPaymentTermModal(propId, t); }));
						termsPane.querySelectorAll('.prov-del-term').forEach(btn => btn.addEventListener('click', async () => {
							if (!await App.notify.confirm('Delete this payment term?')) return;
							// @ts-ignore
							const res = await this.api('delete_payment_term', { id: btn.dataset.termId });
							if (res?.status === 'success') { this.showToast('Payment term deleted', 'success'); this.showPropertyOverviewModal(propId); }
						}));

						// Render reminder history below the terms table
						if (terms.length) {
							const histBox = termsPane.querySelector('#prov-term-reminder-history');
							if (histBox) {
								histBox.innerHTML = '<div class="text-center py-2"><span class="spinner-border spinner-border-sm text-muted"></span></div>';
								const rRes = await this.api('get_payment_term_reminders', { property_id: propId }, 'GET', false);
								if (!document.getElementById('property-overview-modal')) return;
								const reminders = rRes?.data || [];
								if (reminders.length) {
									const typeLabel = { term_created: '<span class="badge bg-info">Created</span>', payment_due: '<span class="badge bg-warning text-dark">Due Reminder</span>' };
									const rRows = reminders.map(r => `<tr>
										<td>${r.sent_at ? new Date(r.sent_at).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '\u2014'}</td>
										<td>${typeLabel[r.reminder_type] || this.sanitizeHTML(r.reminder_type)}</td>
										<td>${r.due_date || '\u2014'}</td>
									</tr>`).join('');
									histBox.innerHTML = `<div class="mt-3"><h6 class="text-muted small fw-bold mb-2"><i class="bi bi-envelope-check me-1"></i>Email Reminder History</h6>
										<div class="table-responsive" style="max-height:150px;overflow-y:auto"><table class="table table-sm table-hover mb-0">
										<thead><tr><th scope="col">Sent</th><th scope="col">Type</th><th scope="col">Due Date</th></tr></thead>
										<tbody>${rRows}</tbody></table></div></div>`;
								} else {
									histBox.innerHTML = '<div class="mt-2 text-muted small"><i class="bi bi-envelope me-1"></i>No email reminders sent yet.</div>';
								}
							}
						}
					}

					// Render tenant info
					const tenantPane = document.getElementById('prov-tab-tenant');
					if (tenantPane) {
						const tenantResult = await this.api('get_property_tenant', { property_id: propId }, 'GET', false);
						if (!document.getElementById('property-overview-modal')) return;
						const tenant = tenantResult?.data;
						if (tenant) {
							tenantPane.innerHTML = `<div class="row g-2">
								<div class="col-6"><strong class="text-muted small">Name</strong><div>${this.sanitizeHTML(tenant.tenant_name)}</div></div>
								<div class="col-6"><strong class="text-muted small">Relationship</strong><div>${(tenant.relationship_to_owner || '\u2014').replace('_', ' ')}</div></div>
								<div class="col-6"><strong class="text-muted small">Phone</strong><div>${tenant.tenant_phone || '\u2014'}</div></div>
								<div class="col-6"><strong class="text-muted small">Email</strong><div>${tenant.tenant_email || '\u2014'}</div></div>
								<div class="col-6"><strong class="text-muted small">Move-in</strong><div>${tenant.move_in_date || '\u2014'}</div></div>
								<div class="col-6"><strong class="text-muted small">Move-out</strong><div>${tenant.move_out_date || 'Currently Occupying'}</div></div>
								${tenant.rental_fee ? `<div class="col-6"><strong class="text-muted small">Monthly Rental</strong><div>${this.formatCurrency(tenant.rental_fee)}</div></div>` : ''}
								${tenant.deposit_amount ? `<div class="col-6"><strong class="text-muted small">Security Deposit</strong><div>${this.formatCurrency(tenant.deposit_amount)}</div></div>` : ''}
								${tenant.notes ? `<div class="col-12"><strong class="text-muted small">Notes</strong><div class="small">${this.sanitizeHTML(tenant.notes)}</div></div>` : ''}
							</div>`;
						} else {
							tenantPane.innerHTML = '<div class="text-center text-muted py-3"><i class="bi bi-person-vcard fs-4 d-block mb-1"></i>No tenant on record.</div>';
						}
					}

					// Render vehicles
					const vehiclesPane = document.getElementById('prov-tab-vehicles');
					if (vehiclesPane) {
						const vehResult = await this.api('get_property_vehicles', { property_id: propId }, 'GET', false);
						if (!document.getElementById('property-overview-modal')) return;
						const vehicles = vehResult?.data || [];
						vehiclesPane.innerHTML = vehicles.length
							? `<div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th scope="col">Sticker #</th><th scope="col">Plate</th><th scope="col">Vehicle</th><th scope="col">Year</th></tr></thead><tbody>${vehicles.map(v => `<tr><td class="fw-bold">${v.sticker_number}</td><td>${this.sanitizeHTML(v.plate_number || '\u2014')}</td><td>${this.sanitizeHTML(v.vehicle_make_model || '\u2014')}</td><td>${v.year_issued || '\u2014'}</td></tr>`).join('')}</tbody></table></div>`
							: '<div class="text-center text-muted py-3"><i class="bi bi-car-front fs-4 d-block mb-1"></i>No vehicles registered.</div>';
					}
				} else {
					// API error \u2014 show message in all tabs
					const errMsg = '<div class="text-center text-muted py-3">Could not load data.</div>';
					const pp = document.getElementById('prov-tab-payments');
					const ap = document.getElementById('prov-tab-arrears');
					const tp = document.getElementById('prov-tab-terms');
					const tnp = document.getElementById('prov-tab-tenant');
					const vp = document.getElementById('prov-tab-vehicles');
					if (pp) pp.innerHTML = errMsg;
					if (ap) ap.innerHTML = errMsg;
					if (tp) tp.innerHTML = errMsg;
					if (tnp) tnp.innerHTML = errMsg;
					if (vp) vp.innerHTML = errMsg;
				}
			};

App._showPaymentTermModal = function (propertyId, existingTerm) {
				const isEdit = !!existingTerm;
				const t = existingTerm || {};
				const termTypes = [
					{ value: 'quarterly', label: 'Quarterly (every 3 months)' },
					{ value: 'semi_annual', label: 'Semi-Annual (every 6 months)' },
					{ value: 'annual', label: 'Annual (every 12 months)' },
					{ value: 'custom', label: 'Custom' }
				];
				const statusOpts = ['active', 'completed', 'cancelled', 'defaulted'];
				const body = `
					<form id="payment-term-form">
						<input type="hidden" name="id" value="${t.id || ''}">
						<input type="hidden" name="property_id" value="${propertyId}">
						<div class="row g-3">
							<div class="col-md-6">
								<label class="form-label">Term Type <span class="text-danger">*</span></label>
								<select class="form-select" name="term_type" id="pt-term-type" required>
									${termTypes.map(tt => `<option value="${tt.value}" ${t.term_type === tt.value ? 'selected' : ''}>${tt.label}</option>`).join('')}
								</select>
							</div>
							<div class="col-md-6" id="pt-custom-months-wrap" style="display:${t.term_type === 'custom' ? 'block' : 'none'}">
								<label class="form-label">Custom Months</label>
								<input type="number" class="form-control" name="custom_months" value="${t.custom_months || ''}" min="1" max="60">
							</div>
							<div class="col-md-6">
								<label class="form-label">Start Date <span class="text-danger">*</span></label>
								<input type="date" class="form-control" name="start_date" value="${t.start_date || ''}" required>
							</div>
							<div class="col-md-6">
								<label class="form-label">End Date</label>
								<input type="date" class="form-control" name="end_date" value="${t.end_date || ''}">
							</div>
							<div class="col-md-6">
								<label class="form-label">Amount per Period</label>
								<input type="number" class="form-control" name="amount_per_period" value="${t.amount_per_period || ''}" step="0.01" min="0">
							</div>
							<div class="col-md-6">
								<label class="form-label">Status</label>
								<select class="form-select" name="status">
									${statusOpts.map(s => `<option value="${s}" ${(t.status || 'active') === s ? 'selected' : ''}>${s.charAt(0).toUpperCase() + s.slice(1)}</option>`).join('')}
								</select>
							</div>
							<div class="col-12">
								<label class="form-label">Notes</label>
								<textarea class="form-control" name="notes" rows="2">${this.sanitizeHTML(t.notes || '')}</textarea>
							</div>
						</div>
					</form>`;
				this.renderModal({
					id: 'payment-term-modal',
					title: isEdit ? 'Edit Payment Term' : 'Add Payment Term',
					body,
					footer: `<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" form="payment-term-form" class="btn btn-primary">${isEdit ? 'Save Changes' : 'Add Term'}</button>`
				});
				// Stack above the property overview modal
				const ptModal = document.getElementById('payment-term-modal');
				if (ptModal) {
					ptModal.style.zIndex = '1070';
					ptModal.addEventListener('shown.bs.modal', () => {
						const backdrops = document.querySelectorAll('.modal-backdrop');
						// @ts-ignore
						if (backdrops.length > 1) backdrops[backdrops.length - 1].style.zIndex = '1065';
					}, { once: true });
					ptModal.addEventListener('hidden.bs.modal', () => {
						ptModal.remove();
						// Remove the extra backdrop if the property overview modal is still open
						const remaining = document.querySelectorAll('.modal-backdrop');
						if (remaining.length > 1) remaining[remaining.length - 1].remove();
						// Ensure body keeps modal-open class since property overview is still shown
						document.body.classList.add('modal-open');
					}, { once: true });
				}
				document.getElementById('pt-term-type')?.addEventListener('change', (e) => {
					// @ts-ignore
					document.getElementById('pt-custom-months-wrap').style.display = e.target.value === 'custom' ? 'block' : 'none';
				});
				document.getElementById('payment-term-form')?.addEventListener('submit', async (e) => {
					e.preventDefault();
					// @ts-ignore
					const fd = new FormData(e.target);
					const payload = Object.fromEntries(fd.entries());
					payload.type = 'save_payment_term';
					const res = await this.api('save_payment_term', payload);
					if (res?.status === 'success') {
						this.showToast(isEdit ? 'Payment term updated' : 'Payment term added. Email notification sent to homeowner.', 'success');
						bootstrap.Modal.getInstance(document.getElementById('payment-term-modal'))?.hide();
						this.showPropertyOverviewModal(propertyId);
					}
				});
			};

App.handleBulkEditActionProperties = async function (ids) {
                const modalId = 'bulk-edit-properties-modal';
                const statusOptions = this.buildLookupOptionsHTML('property_status');

                const modalHTML = `
                <div class="modal fade" id="${modalId}" tabindex="-1">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title">Bulk Edit ${ids.length} Properties</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p>The changes made here will apply to all selected properties.</p>
                                <div class="mb-3">
                                    <label for="bulk-property-status" class="form-label"><strong>Set Property Status</strong></label>
                                    <select id="bulk-property-status" class="form-select"><option value="">-- Don't Change --</option>${statusOptions}</select>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-primary" id="save-bulk-property-changes">Save Changes</button>
                            </div>
                        </div>
                    </div>
                </div>`;
                
                document.getElementById('modal-container').innerHTML = modalHTML;
                const modalEl = document.getElementById(modalId);
                const modal = new bootstrap.Modal(modalEl);

                document.getElementById('save-bulk-property-changes').onclick = async () => {
                    // @ts-ignore
                    const newStatus = document.getElementById('bulk-property-status').value;
                    if (!newStatus) { App.notify.warning('Please select a status to apply.'); return; }
                    const payload = {
                        ids: ids,
                        field: 'status',
                        value: newStatus
                    };

                    if (await App.notify.confirm(`Are you sure you want to change the status of ${ids.length} properties to "${newStatus}"?`)) {
                        const result = await this.api('bulk_update_properties', payload, 'POST');
                        if (result) {
                            modal.hide();
                            App.notify.success(result.message);
                            this.propertiesState.allData = []; // Force refresh
                            this.router();
                        }
                    }
                };
                
                modalEl.addEventListener('hidden.bs.modal', () => { document.getElementById('modal-container').innerHTML = ''; }, { once: true });
                modal.show();
            };

App.showPropertyImportModal = function () {
                if (!this.hasAccess('properties_edit')) {
                    return this.showNotification('You do not have permission to import properties.', 'warning');
                }
                this._propImportRows = [];
                const body = `
                    <p class="text-muted small">Bulk-add lots from a CSV. Required columns: <code>block</code>, <code>lot</code>, <code>lot_area</code>, <code>model</code>. Optional: <code>status</code> (must match a label under Settings &rsaquo; Property Status, e.g. Vacant/Occupied — defaults to your configured default status if omitted). Existing block/lot pairs are skipped.</p>
                    <a href="data:text/csv;charset=utf-8,block%2Clot%2Clot_area%2Cmodel%0A1%2C1%2C150.5%2CDuplex%0A1%2C2%2C175%2CSingle%0A2%2C1%2C200%2CBungalow%0A" download="properties_template.csv" class="btn btn-sm btn-outline-secondary mb-3"><i class="bi bi-download me-1"></i>Download template</a>
                    <input type="file" id="prop-import-file" class="form-control mb-2" accept=".csv,text/csv">
                    <div id="prop-import-preview"></div>`;
                const footer = `
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="prop-import-submit" disabled><i class="bi bi-cloud-upload me-1"></i>Import</button>`;
                this.renderModal({ id: 'prop-import-modal', title: '<i class="bi bi-cloud-upload me-2"></i>Import Properties', body, footer, size: 'lg' });

                const fileInput = document.getElementById('prop-import-file');
                const preview = document.getElementById('prop-import-preview');
                const submitBtn = document.getElementById('prop-import-submit');

                fileInput?.addEventListener('change', async (e) => {
                    const f = e.target.files?.[0];
                    if (!f) return;
                    if (f.size > 5 * 1024 * 1024) { this.showNotification('CSV too large (max 5 MB).', 'warning'); return; }
                    const parsed = this._wizardCsvParse(await f.text());
                    this._propImportRows = parsed.rows || [];
                    const errs = parsed.errors || [];
                    if (this._propImportRows.length === 0) {
                        preview.innerHTML = `<div class="alert alert-danger small mb-0">${errs.length ? `<ul class="mb-0">${errs.map(x => `<li>${this.sanitizeHTML(x)}</li>`).join('')}</ul>` : 'No valid rows found in this file.'}</div>`;
                        submitBtn.disabled = true;
                        return;
                    }
                    preview.innerHTML = `<div class="alert alert-info small mb-0"><i class="bi bi-check2-circle me-1"></i><strong>${this._propImportRows.length}</strong> row(s) ready to import.${errs.length ? ` <span class="text-warning">${errs.length} note(s).</span>` : ''}</div>`;
                    submitBtn.disabled = false;
                });

                submitBtn?.addEventListener('click', async () => {
                    if (!this._propImportRows.length) return;
                    submitBtn.disabled = true;
                    submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing…';
                    const res = await this.api('import_properties_csv', { rows: this._propImportRows }, 'POST');
                    if (res?.status === 'success') {
                        const inserted = Number.parseInt(res.inserted || 0, 10);
                        const skipped = Number.parseInt(res.skipped || 0, 10);
                        const errs = Array.isArray(res.errors) ? res.errors : [];
                        this.showNotification(`Imported ${inserted} propert${inserted === 1 ? 'y' : 'ies'}${skipped ? ` (${skipped} skipped)` : ''}${errs.length ? `, ${errs.length} rows had problems.` : '.'}`, errs.length ? 'warning' : 'success');
                        bootstrap.Modal.getInstance(document.getElementById('prop-import-modal'))?.hide();
                        const main = document.querySelector('main');
                        if (main) this.renderPropertiesPage(main);
                    } else {
                        this.showNotification(res?.message || 'Import failed.', 'danger');
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = '<i class="bi bi-cloud-upload me-1"></i>Import';
                    }
                });
            };

// True only for a real get_properties reply: an object that carries the lot list (which may legitimately be empty).
App._propertiesPayloadOk = function (data) {
                return !!data && typeof data === 'object' && Array.isArray(data.data);
            };

App._propertiesLoadFailedHtml = function (reason) {
                return `<div class="alert alert-danger m-3 d-flex align-items-center flex-wrap gap-2" role="alert">
                    <div class="flex-grow-1"><strong>The properties list could not be loaded.</strong> Your records are not affected.
                        <div class="small">${this.sanitizeHTML(String(reason || ''))}</div></div>
                    <button type="button" class="btn btn-sm btn-outline-danger" id="prop-load-retry"><i class="bi bi-arrow-clockwise me-1"></i>Try again</button>
                </div>`;
            };

App.renderPropertiesPage = async function (container) {
                if (!this.hasAccess('properties')) return this.renderAccessDenied(container);
                container.innerHTML = '<div class="pt-3 pb-2"><h3 class="mb-1">Properties</h3><p class="text-muted mb-0">Loading…</p></div>';
                
                // Initialize enhanced properties state
                if (!this.propertiesState.groupBy) {
                    this.propertiesState.groupBy = 'block'; // Default grouping
                    this.propertiesState.secondarySort = 'block_lot';
                }
                
                const apiParams = { standing: this.propertiesState.filterStanding, status: this.propertiesState.filterStatus, pasalo: this.propertiesState.filterPasalo, moved_in: this.propertiesState.filterMovedIn, membership: this.propertiesState.filterMembership, developer: this.propertiesState.filterDeveloper, advance: this.propertiesState.filterAdvance, balance: this.propertiesState.filterBalance };
                this._lastApiError = null;   // api() only ever sets this, so clear it: the reason shown below must belong to THIS request
                const [data, behaviorResult] = await Promise.all([
                    this.api('get_properties', apiParams, 'GET'),
                    this.api('get_payment_behavior', {}, 'GET')
                ]);
                // A failed request must never read as "you have no properties". api() answers null on an error status,
                // and hands back a raw Response when the server replies with something that is not JSON (a PHP error page);
                // neither carries a `data` list, so both land here instead of falling through to the empty-registry screen.
                if (!this._propertiesPayloadOk(data)) {
                    container.innerHTML = this._propertiesLoadFailedHtml(this._lastApiError || (data ? 'The server sent a reply this page could not read.' : 'The properties list did not load.'));
                    container.querySelector('#prop-load-retry')?.addEventListener('click', () => this.renderPropertiesPage(container));
                    return;
                }

                const behaviorMap =(behaviorResult && behaviorResult.data) ? behaviorResult.data : {};

                // Property limit info from SaaS plan
                const propLimit = data.property_limit || {};
                const limitMax = propLimit.max || 0;
                const limitCurrent = propLimit.current || 0;
                const limitRemaining = propLimit.remaining ?? -1;

                // Ground-truth total (unfiltered COUNT(*) from the server), independent
                // of the standing/status filters applied to allData below — used by the
                // onboarding checklist so "properties added" doesn't read as false once
                // freshly-imported lots get hidden by the default "hide N/A" filter.
                this.propertiesState.totalCount = limitCurrent;

                this.propertiesState.allData = (data.data ?? []).map(p => {
                    p.owner_name = `${p.first_name || ''} ${p.last_name || ''}`.trim() || 'N/A'; 
                    p.block_lot = this.formatBlockLot(p.block, p.lot);
                    const standingLabel = p.standing || 'N/A';
                    p.standing_clean = standingLabel.startsWith('Delinquent') ? 'Delinquent' : (standingLabel.startsWith('On Terms') ? 'On Terms' : standingLabel);
                    p.outstanding_balance_display = this.formatCurrency(p.total_arrears || 0);
                    p.advance_balance_display = this.formatCurrency(p.advance_payment || 0);
                    p.balance_status = p.total_arrears > 0 ? 'delinquent' : (p.advance_payment > 0 ? 'advance' : 'current');
                    // Attach payment behavior
                    const bh = behaviorMap[p.id];
                    p.payment_behavior = bh ? bh.behavior : '';
                    p.payment_behavior_data = bh || null;
                    return p; 
                });
                
                const columnConfig = { 
                    block_lot: { 
                        header: 'Block/Lot', 
                        tooltip: 'Block and Lot number of the property',
                        defaultVisible: true,
                        sortable: true,
                        formatter: (val) => `<strong>${val}</strong>`
                    }, 
                    owner_name: { 
                        header: 'Owner', 
                        tooltip: 'Registered property owner name',
                        defaultVisible: true,
                        sortable: true 
                    }, 
                    lot_area: { 
                        header: 'Lot Area (sqm)', 
                        tooltip: 'Total lot area in square meters',
                        defaultVisible: false,
                        sortable: true,
                        class: 'text-end'
                    }, 
                    status: { 
                        header: 'Prop. Status', 
                        tooltip: 'Current property status (e.g. Active, Vacant, etc.)',
                        defaultVisible: true,
                        sortable: true,
                        formatter: (val) => {
                            return `<span class="badge bg-${App.getLookupBadgeColor('property_status', val)}">${val}</span>`;
                        }
                    }, 
                    standing: { 
                        header: 'Payment Standing', 
                        tooltip: 'Payment standing based on unpaid monthly dues',
                        defaultVisible: true,
                        sortable: true,
                        sortKey: 'unpaid_arrear_months',
                        formatter: (val, item) => {
                            const isOnTerms = (val || '').includes('On Terms');
                            const badges = {
                                'Good Standing': 'bg-success',
                                'Delinquent': 'bg-danger',
                                'N/A': 'bg-secondary'
                            };
                            const badgeClass = isOnTerms ? 'bg-info' : (badges[item.standing_clean] || 'bg-dark');
                            const subtext = item.unpaid_arrear_months > 0 && !isOnTerms ? ` (${item.unpaid_arrear_months} mo.)` : '';
                            // Show payment terms indicator for delinquent properties with active terms
                            const termsIndicator = !isOnTerms && Number(item.has_payment_terms) === 1 ? ' <span class="badge bg-info" title="Has active payment terms" style="font-size:0.65rem"><i class="bi bi-calendar-check"></i> On Terms</span>' : '';
                            return `<span class="badge ${badgeClass}">${val}</span><span class="text-muted small ms-1">${subtext}</span>${termsIndicator}`;
                        }
                    },
                    payment_behavior: {
                        header: 'Behavior',
                        tooltip: 'Payment behavior classification based on arrears history',
                        defaultVisible: true,
                        sortable: true,
                        formatter: (val) => {
                            if (!val) return '<span class="text-muted">\u2014</span>';
                            const styles = {
                                'Excellent': { bg: '#d1fae5', color: '#065f46', icon: 'star-fill' },
                                'Good':      { bg: '#dbeafe', color: '#1e40af', icon: 'hand-thumbs-up-fill' },
                                'At Risk':   { bg: '#fef3c7', color: '#92400e', icon: 'exclamation-triangle-fill' },
                                'Habitual':  { bg: '#fed7aa', color: '#9a3412', icon: 'arrow-repeat' },
                                'Chronic':   { bg: '#fecaca', color: '#991b1b', icon: 'x-octagon-fill' },
                                'New':        { bg: '#f3f4f6', color: '#374151', icon: 'clock-history' }
                            };
                            const s = styles[val] || { bg: '#e5e7eb', color: '#111', icon: 'question-circle' };
                            return `<span class="badge behavior-badge" style="background:${s.bg};color:${s.color};font-size:0.7rem"><i class="bi bi-${s.icon} me-1"></i>${val}</span>`;
                        }
                    },
                    outstanding_balance_display: { 
                        header: 'Outstanding Balance', 
                        tooltip: 'Total unpaid arrears balance',
                        defaultVisible: true,
                        sortable: true,
                        sortKey: 'total_arrears',
                        class: 'text-end',
                        // @ts-ignore
                        formatter: (val, item) => {
                            if (item.total_arrears > 0) {
                                return `<span style="color: var(--danger-color); font-weight: 600;">${this.formatCurrency(item.total_arrears)}</span>`;
                            }
                            return `<span class="text-muted">${this.formatCurrency(0)}</span>`;
                        }
                    },
                    advance_balance_display: { 
                        header: 'Advance Payment', 
                        tooltip: 'Advance payment credit available for future dues',
                        defaultVisible: true,
                        sortable: true,
                        sortKey: 'advance_payment',
                        class: 'text-end',
                        // @ts-ignore
                        formatter: (val, item) => {
                            if (item.advance_payment > 0) {
                                return `<span style="color: var(--success-color); font-weight: 600;">+${this.formatCurrency(item.advance_payment)}</span>`;
                            }
                            return `<span class="text-muted">${this.formatCurrency(0)}</span>`;
                        }
                    },
                    unpaid_arrear_months: { 
                        header: '# Unpaid Months', 
                        tooltip: 'Number of months with unpaid dues',
                        defaultVisible: false,
                        sortable: true,
                        class: 'text-center'
                    }, 
                    buyers_acceptance_date: { 
                        header: 'Acceptance Date', 
                        tooltip: 'Date the buyer accepted the property',
                        defaultVisible: false,
                        sortable: true 
                    },
                    move_in_date: { 
                        header: 'Move-in Date', 
                        tooltip: 'Date the owner moved into the property',
                        defaultVisible: false,
                        sortable: true 
                    }, 
                    is_pasalo: { 
                        header: 'Pasalo', 
                        tooltip: 'Whether property ownership was transferred (pasalo)',
                        defaultVisible: false,
                        sortable: true,
                        formatter: (val) => Number(val) === 1 ? '<span class="badge bg-warning">Yes</span>' : '<span class="text-muted">No</span>' 
                    },
                    acquired_by_developer: {
                        header: 'Dev. Acquired',
                        tooltip: 'Whether this property was foreclosed and acquired by the subdivision developer',
                        defaultVisible: false,
                        sortable: true,
                        formatter: (val) => Number(val) === 1 ? '<span class="badge bg-info">Developer</span>' : '<span class="text-muted">No</span>'
                    },
                    membership_fee_paid: {
                        header: 'Membership',
                        tooltip: 'Whether the one-time membership fee has been paid',
                        defaultVisible: false,
                        sortable: true,
                        formatter: (val) => Number(val) === 1 ? '<span class="badge bg-success">Paid</span>' : '<span class="badge bg-secondary">Unpaid</span>'
                    }, 
                    model: { 
                        header: 'Model', 
                        tooltip: 'House model or design type',
                        defaultVisible: false,
                        sortable: false 
                    },
                    phone: { 
                        header: 'Contact', 
                        tooltip: 'Owner contact phone number',
                        defaultVisible: false,
                        sortable: true 
                    },
                    email: { 
                        header: 'Email', 
                        tooltip: 'Owner email address',
                        defaultVisible: false,
                        sortable: true 
                    },
                };
                
                // ENHANCED: Advanced filter bar with grouping and sorting options
                const filterBarHTML = `
                    <div class="row g-3 mb-3">
                        <div class="col-lg-3 col-md-6">
                            <label for="standing-filter" class="form-label form-label-sm"><strong>Payment Standing</strong></label>
                            <select class="form-select form-select-sm" id="standing-filter">
                                <option value="all" ${this.propertiesState.filterStanding === 'all' ? 'selected' : ''}>All Standings</option>
                                <option value="billable" ${this.propertiesState.filterStanding === 'billable' ? 'selected' : ''}>Billable Only (hide N/A)</option>
                                <option value="good" ${this.propertiesState.filterStanding === 'good' ? 'selected' : ''}>Good Standing</option>
                                <option value="delinquent" ${this.propertiesState.filterStanding === 'delinquent' ? 'selected' : ''}>Delinquent</option>
                                <option value="na" ${this.propertiesState.filterStanding === 'na' ? 'selected' : ''}>N/A (Not Yet Billable)</option>
                                <option value="on_terms" ${this.propertiesState.filterStanding === 'on_terms' ? 'selected' : ''}>On Terms</option>
                            </select>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <label for="status-filter" class="form-label form-label-sm"><strong>Property Status</strong></label>
                            <select class="form-select form-select-sm" id="status-filter">
                                <option value="all">All Statuses</option>
                                ${this.getLookupOptions('property_status').map(o => `<option value="${o.lookup_key}" ${this.propertiesState.filterStatus === o.lookup_key ? 'selected' : ''}>${o.label}</option>`).join('')}
                            </select>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <label for="membership-filter" class="form-label form-label-sm"><strong>Membership Fee</strong></label>
                            <select class="form-select form-select-sm" id="membership-filter">
                                <option value="all" ${this.propertiesState.filterMembership === 'all' ? 'selected' : ''}>All</option>
                                <option value="paid" ${this.propertiesState.filterMembership === 'paid' ? 'selected' : ''}>Paid</option>
                                <option value="unpaid" ${this.propertiesState.filterMembership === 'unpaid' ? 'selected' : ''}>Unpaid</option>
                            </select>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <label for="advance-filter" class="form-label form-label-sm"><strong>Advance Payment</strong></label>
                            <select class="form-select form-select-sm" id="advance-filter">
                                <option value="all" ${this.propertiesState.filterAdvance === 'all' ? 'selected' : ''}>All</option>
                                <option value="yes" ${this.propertiesState.filterAdvance === 'yes' ? 'selected' : ''}>With Advance</option>
                                <option value="no" ${this.propertiesState.filterAdvance === 'no' ? 'selected' : ''}>No Advance</option>
                            </select>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-lg-2 col-md-4">
                            <label for="balance-filter" class="form-label form-label-sm"><strong>Balance</strong></label>
                            <select class="form-select form-select-sm" id="balance-filter">
                                <option value="all" ${this.propertiesState.filterBalance === 'all' ? 'selected' : ''}>All</option>
                                <option value="with_balance" ${this.propertiesState.filterBalance === 'with_balance' ? 'selected' : ''}>With Balance</option>
                                <option value="no_balance" ${this.propertiesState.filterBalance === 'no_balance' ? 'selected' : ''}>No Balance</option>
                            </select>
                        </div>
                        <div class="col-lg-2 col-md-4">
                            <label for="pasalo-filter" class="form-label form-label-sm"><strong>Pasalo</strong></label>
                            <select class="form-select form-select-sm" id="pasalo-filter">
                                <option value="all">All</option>
                                <option value="yes" ${this.propertiesState.filterPasalo === 'yes' ? 'selected' : ''}>Yes</option>
                                <option value="no" ${this.propertiesState.filterPasalo === 'no' ? 'selected' : ''}>No</option>
                            </select>
                        </div>
                        <div class="col-lg-2 col-md-4">
                            <label for="moved-in-filter" class="form-label form-label-sm"><strong>Moved In</strong></label>
                            <select class="form-select form-select-sm" id="moved-in-filter">
                                <option value="all">All</option>
                                <option value="yes" ${this.propertiesState.filterMovedIn === 'yes' ? 'selected' : ''}>Yes</option>
                                <option value="no" ${this.propertiesState.filterMovedIn === 'no' ? 'selected' : ''}>No</option>
                            </select>
                        </div>
                        <div class="col-lg-3 col-md-6">
                            <label for="developer-filter" class="form-label form-label-sm"><strong>Acquired by Developer</strong></label>
                            <select class="form-select form-select-sm" id="developer-filter">
                                <option value="all" ${this.propertiesState.filterDeveloper === 'all' ? 'selected' : ''}>All</option>
                                <option value="yes" ${this.propertiesState.filterDeveloper === 'yes' ? 'selected' : ''}>Developer-Acquired</option>
                                <option value="no" ${this.propertiesState.filterDeveloper === 'no' ? 'selected' : ''}>Not Developer-Acquired</option>
                            </select>
                        </div>
                        <div class="col-lg-3 col-md-6 d-flex align-items-end">
                            <button class="btn btn-sm btn-outline-danger w-100" id="reset-all-filters-btn">
                                <i class="bi bi-x-circle"></i> Clear All Filters
                            </button>
                        </div>
                    </div>
                    <hr class="my-2">
                    <div class="row g-3">
                        <div class="col-lg-3">
                            <label for="group-by" class="form-label form-label-sm"><strong>Group By</strong></label>
                            <select class="form-select form-select-sm" id="group-by">
                                <option value="standing" ${this.propertiesState.groupBy === 'standing' ? 'selected' : ''}>Payment Standing</option>
                                <option value="status" ${this.propertiesState.groupBy === 'status' ? 'selected' : ''}>Property Status</option>
                                <option value="block" ${this.propertiesState.groupBy === 'block' ? 'selected' : ''}>Block</option>
                                <option value="none" ${this.propertiesState.groupBy === 'none' ? 'selected' : ''}>No Grouping</option>
                            </select>
                        </div>
                        <div class="col-lg-3">
                            <label for="secondary-sort" class="form-label form-label-sm"><strong>Then Sort By</strong></label>
                            <select class="form-select form-select-sm" id="secondary-sort">
                                <option value="block_lot" ${this.propertiesState.secondarySort === 'block_lot' ? 'selected' : ''}>Block/Lot Number</option>
                                <option value="owner_name" ${this.propertiesState.secondarySort === 'owner_name' ? 'selected' : ''}>Owner Name</option>
                                <option value="total_arrears" ${this.propertiesState.secondarySort === 'total_arrears' ? 'selected' : ''}>Outstanding Balance</option>
                                <option value="unpaid_arrear_months" ${this.propertiesState.secondarySort === 'unpaid_arrear_months' ? 'selected' : ''}>Months Delinquent</option>
                                <option value="move_in_date" ${this.propertiesState.secondarySort === 'move_in_date' ? 'selected' : ''}>Move-In Date</option>
                            </select>
                        </div>
                        <div class="col-lg-2">
                            <label for="sort-direction" class="form-label form-label-sm"><strong>Direction</strong></label>
                            <select class="form-select form-select-sm" id="sort-direction">
                                <option value="asc" ${this.propertiesState.secondaryDir === 'asc' ? 'selected' : ''}>Ascending</option>
                                <option value="desc" ${this.propertiesState.secondaryDir === 'desc' ? 'selected' : ''}>Descending</option>
                            </select>
                        </div>
                        <div class="col-lg-4 d-flex align-items-end">
                            <button class="btn btn-sm btn-outline-secondary w-100" id="reset-sorting-btn">
                                <i class="bi bi-arrow-clockwise"></i> Reset to Default
                            </button>
                        </div>
                    </div>`;

                // Compact inline summary strip
                const summaryRenderer = (data) => {
                    const cleanData = data.filter(d => !d._isGroupHeader);
                    const statusCounts = cleanData.reduce((acc, prop) => {
                        const status = prop.status || 'Unknown';
                        acc[status] = (acc[status] || 0) + 1;
                        return acc;
                    }, {});

                    const standingCounts = cleanData.reduce((acc, prop) => {
                        const standing = prop.standing_clean || prop.standing || 'N/A';
                        if (!acc[standing]) acc[standing] = { count: 0, balance: 0 };
                        acc[standing].count += 1;
                        acc[standing].balance += prop.total_arrears || 0;
                        return acc;
                    }, {});

                    const totalDelinquency = cleanData.reduce((sum, prop) => sum + (prop.total_arrears || 0), 0);
                    const totalAdvance = cleanData.reduce((sum, prop) => sum + (prop.advance_payment || 0), 0);

                    const delinquentCount = standingCounts['Delinquent']?.count || 0;
                    const goodCount = standingCounts['Good Standing']?.count || 0;
                    const naCount = standingCounts['N/A']?.count || 0;
                    const onTermsCount = standingCounts['On Terms']?.count || 0;
                    const advanceCount = cleanData.filter(p => (p.advance_payment || 0) > 0).length;
                    const vacantCount = statusCounts['Vacant'] || 0;
                    const occupiedCount = statusCounts['Occupied'] || 0;
                    const developerCount = cleanData.filter(p => Number(p.acquired_by_developer) === 1).length;
                    // @ts-ignore
                    const noMembershipCount = cleanData.filter(p => !p.membership_fee_paid || Number(p.membership_fee_paid) === 0).length;

                    return `
                        <div class="prop-summary-strip">
                            <span class="summary-item" title="${occupiedCount} occupied, ${vacantCount} vacant"><i class="bi bi-buildings text-primary"></i> <strong>${cleanData.length}</strong> Properties</span>
                            <span class="summary-divider"></span>
                            <span class="summary-item text-danger" title="${delinquentCount} accounts"><i class="bi bi-exclamation-triangle"></i> <strong>${this.formatCurrency(totalDelinquency)}</strong> Delinquent (${delinquentCount})</span>
                            <span class="summary-divider"></span>
                            <span class="summary-item text-success" title="${advanceCount} units prepaid"><i class="bi bi-patch-check"></i> <strong>${goodCount}</strong> Good Standing</span>
                            ${onTermsCount > 0 ? `<span class="summary-divider"></span><span class="summary-item text-info" title="${onTermsCount} on payment terms"><i class="bi bi-calendar-check"></i> <strong>${onTermsCount}</strong> On Terms</span>` : ''}
                            <span class="summary-divider"></span>
                            <span class="summary-item" style="color: var(--accent-color)" title="${advanceCount} units"><i class="bi bi-arrow-up-circle"></i> <strong>${this.formatCurrency(totalAdvance)}</strong> Advance</span>
                            <span class="summary-divider"></span>
                            <span class="summary-item text-muted"><i class="bi bi-house"></i> ${vacantCount} Vacant \u2014 ${naCount} N/A</span>
                            ${developerCount > 0 ? `<span class="summary-divider"></span><span class="summary-item text-info"><i class="bi bi-building-gear"></i> ${developerCount} Dev. Acquired</span>` : ''}
                        </div>`;
                };

                const actionColumnRenderer = p => {
                    let buttons = '';
                    if (this.hasAccess('properties_edit')) {
                        if (!p.owner_id) {
                            buttons += `<button class="btn btn-sm btn-success register-owner-btn me-1" data-id="${p.id}" title="Register new homeowner for this property"><i class="bi bi-person-plus-fill"></i></button>`;
                        }
                        buttons += `<button class="btn btn-sm btn-outline-primary edit-btn" title="Edit property details"><i class="bi bi-pencil"></i></button>`;
                    }
                    return buttons;
                };

                // Property limit banner
                let limitBannerHTML = '';
                if (limitMax > 0) {
                    const pct = Math.round((limitCurrent / limitMax) * 100);
                    const barColor = pct >= 100 ? 'bg-danger' : pct >= 90 ? 'bg-warning' : 'bg-success';
                    const alertClass = pct >= 100 ? 'alert-danger' : pct >= 90 ? 'alert-warning' : '';
                    if (pct >= 90) {
                        limitBannerHTML = `
                            <div class="alert ${alertClass} py-2 px-3 mb-2 d-flex align-items-center gap-2" role="alert">
                                <i class="bi bi-${pct >= 100 ? 'exclamation-triangle-fill' : 'info-circle'}"></i>
                                <div class="flex-grow-1">
                                    <strong>${pct >= 100 ? 'Property limit reached!' : 'Approaching property limit'}</strong>
                                    &mdash; ${limitCurrent} of ${limitMax} properties used (${limitRemaining} remaining).
                                    ${pct >= 100 ? ' Please contact support to raise the limit.' : ''}
                                    <div class="progress mt-1" style="height:4px">
                                        <div class="progress-bar ${barColor}" style="width:${Math.min(pct, 100)}%"></div>
                                    </div>
                                </div>
                            </div>`;
                    }
                }

                // Hint banner: properties exist but the current Standing filter (default
                // "billable" hides N/A) is hiding all of them — most common right after a
                // fresh CSV import, since newly added lots have no owner/acceptance date yet
                // and are classified N/A until a homeowner is assigned.
                let filteredOutBannerHTML = '';
                if (limitCurrent > 0 && this.propertiesState.allData.length === 0 && this.propertiesState.filterStanding !== 'all') {
                    filteredOutBannerHTML = `
                        <div class="alert alert-info py-2 px-3 mb-2 d-flex align-items-center gap-2" role="alert">
                            <i class="bi bi-funnel"></i>
                            <div class="flex-grow-1">
                                You have <strong>${limitCurrent}</strong> ${limitCurrent === 1 ? 'property' : 'properties'} on record, but none match the current Payment Standing filter.
                                Newly added lots show as <strong>N/A</strong> until a homeowner is assigned.
                                <a href="#" id="prop-show-all-standing-link">Show all standings</a>
                            </div>
                        </div>`;
                }

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-2">
                        <h1 class="h3 mb-0">Property Management</h1>
                        <div class="d-flex gap-1 flex-nowrap align-items-center">
                            <a href="resources/properties-guide.html#properties" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                            <button class="btn btn-sm btn-outline-info" id="toggle-prop-insights-btn" title="AI Insights"><i class="bi bi-stars"></i></button>
                            ${this.hasAccess('properties_edit') ? '<button class="btn btn-sm btn-outline-primary" id="prop-import-btn" title="Import from CSV"><i class="bi bi-cloud-upload me-1"></i><span class="d-none d-xl-inline">Import</span></button>' : ''}
                            ${this.hasAccess('properties_edit') ? '<button class="btn btn-sm btn-primary" id="add-property-btn" title="Add Property"><i class="bi bi-plus-lg me-1"></i><span class="d-none d-lg-inline">Add Property</span></button>' : ''}
                            <button class="btn btn-sm btn-outline-success" id="export-properties-excel-btn" title="Export Excel"><i class="bi bi-file-earmark-spreadsheet"></i></button>
                            <div class="btn-group btn-group-sm">
                                <button class="btn btn-danger dropdown-toggle" data-bs-toggle="dropdown" title="Delinquent Notices"><i class="bi bi-envelope-exclamation"></i> <span class="d-none d-xl-inline">Notices</span></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" id="bulk-send-delinquent-btn"><i class="bi bi-envelope me-2"></i>Send via Email</button></li>
                                    <li><button class="dropdown-item" id="bulk-print-delinquent-btn"><i class="bi bi-printer me-2"></i>Print Notices</button></li>
                                </ul>
                            </div>
                            <div class="btn-group btn-group-sm">
                                <button class="btn btn-info dropdown-toggle" data-bs-toggle="dropdown" title="Statement of Accounts"><i class="bi bi-envelope-paper"></i> <span class="d-none d-xl-inline">SOA</span></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" id="bulk-send-soa-btn"><i class="bi bi-envelope me-2"></i>Send via Email</button></li>
                                    <li><button class="dropdown-item" id="bulk-print-soa-btn"><i class="bi bi-printer me-2"></i>Print SOAs</button></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    ${limitBannerHTML}
                    ${filteredOutBannerHTML}
                    ${(limitCurrent === 0 && this.hasAccess('properties_edit')) ? `
                    <div class="card border-success border-2 mb-3" id="prop-empty-state">
                        <div class="card-body text-center py-4">
                            <i class="bi bi-houses text-success" style="font-size:2.5rem"></i>
                            <h5 class="fw-bold mt-2 mb-1">Your property registry is empty</h5>
                            <p class="text-muted mb-3">Import your lots from a CSV to get started &mdash; then you can assign a homeowner to each property.</p>
                            <div class="d-flex gap-2 justify-content-center flex-wrap">
                                <button class="btn btn-success" id="prop-empty-import-btn"><i class="bi bi-cloud-upload me-1"></i>Import from CSV</button>
                                <button class="btn btn-outline-secondary" id="prop-empty-add-btn"><i class="bi bi-plus-lg me-1"></i>Add one manually</button>
                            </div>
                        </div>
                    </div>` : ''}
                    <div id="properties-module-guide"></div>
                    <div id="generic-crud-container"></div>`;
                this.renderModuleGuide('properties', 'properties-module-guide');

                // Toggle AI insights as modal
                const insightsToggle = container.querySelector('#toggle-prop-insights-btn');
                if (insightsToggle) {
                    insightsToggle.addEventListener('click', () => {
                        let insightsHtml = '';
                        // @ts-ignore
                        try { if (window.HOAInsights) insightsHtml = HOAInsights.properties(this.propertiesState.allData) || ''; } catch(e) {}
                        if (!insightsHtml) insightsHtml = '<div class="text-center text-muted py-4">No insights available for the current dataset.</div>';
                        this.renderModal({ id: 'prop-insights-modal', title: '<i class="bi bi-stars me-2"></i>AI Property Insights', body: insightsHtml, size: 'modal-lg' });
                        // Force-expand collapsed AI panels inside the modal
                        setTimeout(() => { document.querySelectorAll('#prop-insights-modal .collapse').forEach(el => el.classList.add('show')); }, 50);
                    });
                }

                const crudContainer = container.querySelector('#generic-crud-container');

                // Apply smart sorting and grouping
                const sortedData = this.smartSortProperties(
                    this.propertiesState.allData, 
                    this.propertiesState.groupBy || 'standing',
                    this.propertiesState.secondarySort || 'status',
                    this.propertiesState.secondaryDir || 'asc'
                );
                this.propertiesState.allData = sortedData;

                // Count active curated filters so the single "Filters" button badge reflects them too
                const propActiveFilterCount = ['filterStanding', 'filterStatus', 'filterMembership', 'filterAdvance', 'filterBalance', 'filterPasalo', 'filterMovedIn', 'filterDeveloper']
                    .filter(k => this.propertiesState[k] && this.propertiesState[k] !== 'all').length;

                if (!crudContainer) {
                    console.error('[properties] #generic-crud-container missing after render');
                    return;
                }

                // @ts-ignore
                await this.renderGenericCRUD(crudContainer, {
                    type: 'properties',
                    state: this.propertiesState,
                    title: '',
                    addButton: false,
                    columnConfig: columnConfig,
                    summaryRenderer: summaryRenderer,
                    actionColumnRenderer: actionColumnRenderer,
                    overviewHandler: (id) => this.showPropertyOverviewModal(id),
                    enableBulkEdit: true,
                    extraFilterPanelHTML: filterBarHTML,
                    extraActiveFilterCount: propActiveFilterCount,
                    exportConfig: { filename: 'properties_export.csv', columns: [
                        { key: 'block', header: 'Block' }, { key: 'lot', header: 'Lot' },
                        { key: 'status', header: 'Status' }, { key: 'first_name', header: 'First Name' }, { key: 'last_name', header: 'Last Name' },
                        { key: 'standing', header: 'Payment Standing' }, { key: 'payment_behavior', header: 'Payment Behavior' },
                        { key: 'total_arrears', header: 'Outstanding Balance' }, { key: 'advance_payment', header: 'Advance Payment' },
                        { key: 'unpaid_arrear_months', header: 'Unpaid Months' },
                        { key: 'membership_fee_paid', header: 'Membership Paid' },
                        { key: 'acquired_by_developer', header: 'Dev. Acquired' }
                    ]}
                });

                // AI Insights now shown via modal, no inline panel needed
            };

App.renderPropertyDetailsPage = async function (container, id) {
                 if (!this.hasAccess('property')) return this.renderAccessDenied(container);
                 
                 const [detailsResult, historyResult, behaviorResult] = await Promise.all([
                    this.api('get_property_details', { id }, 'GET'),
                    this.api('get_property_history', { id }, 'GET'),
                    this.api('get_payment_behavior', { property_id: id }, 'GET')
                 ]);

                 if (!detailsResult) return; 
                 
                 const { property, payments, arrears, total_arrears, advance_credit } = detailsResult.data; 
                 const history = historyResult ? historyResult.data : [];
                 const behaviorMap = (behaviorResult && behaviorResult.data) ? behaviorResult.data : {};
                 const bh = behaviorMap[id] || null;

                 const ownerName = `${property.first_name || ''} ${property.last_name || ''}`.trim() || 'N/A'; 
                 const isDelinquent = total_arrears > 0 && arrears.filter(ar => ar.status === 'unpaid').length >= 4;

                 const paymentRows = payments.map(p => {
                     const rType = p.receipt_type || (p.payment_type?.includes('bond') ? 'AR' : 'OR');
                     const rBadge = rType === 'AR' ? 'bg-info' : 'bg-success';
                     return `<tr><td>${p.payment_date}</td><td>${this.formatStatus(p.payment_type)}</td><td><button type="button" class="btn btn-link btn-sm p-0 prop-receipt-btn" data-payment-id="${p.id || ''}" data-bond="${rType === 'AR' ? '1' : '0'}" aria-label="Open ${rType === 'AR' ? 'bond ' : ''}receipt ${this.sanitizeHTML(String(p.or_number || 'without a number'))}"><span class="badge ${rBadge} me-1" style="font-size:0.6rem" aria-hidden="true">${rType}</span>${this.sanitizeHTML(String(p.or_number || 'N/A'))}</button></td><td class="text-end">${this.formatCurrency(p.amount)}</td></tr>`;
                 }).join('') || '<tr><td colspan="4" class="text-center text-muted">No payments found.</td></tr>'; 
                 
                 const arrearRows = [...arrears]
                    .sort((a, b) => (b.year * 100 + b.month) - (a.year * 100 + a.month))
                    .map(a => {
                        const statusClass = a.remaining_balance <= 0 ? 'success' : (a.amount_paid > 0 ? 'warning' : 'danger');
                        const statusLabel = a.remaining_balance <= 0 ? 'Paid' : (a.amount_paid > 0 ? 'Partial' : 'Unpaid');
                        const typeBadge = a.type === 'penalty' ? ' <span class="badge bg-danger bg-opacity-75" style="font-size:0.6rem">Penalty</span>' : '';
                        return `<tr>
                            <td>${a.period_label}${typeBadge}</td>
                            <td class="text-end">${this.formatCurrency(a.amount)}</td>
                            <td class="text-end">${this.formatCurrency(a.amount_paid)}</td>
                            <td class="text-end">${this.formatCurrency(a.remaining_balance)}</td>
                            <td><span class="badge bg-${statusClass}">${statusLabel}</span></td>
                        </tr>`;
                    })
                    .join('') || '<tr><td colspan="5" class="text-center text-muted">No arrears history.</td></tr>';
                 
                 const historyRows = history.map(h => `
                    <div class="list-group-item">
                        <div class="d-flex w-100 justify-content-between">
                            <p class="mb-1 fw-bold">${this.formatStatus(h.event_type)}</p>
                            <small>${new Date(h.event_date).toLocaleString()}</small>
                        </div>
                        <p class="mb-1">${this.sanitizeHTML(h.description)}</p>
                        <small class="text-muted">By: ${h.username || 'System'}</small>
                    </div>
                 `).join('') || '<div class="list-group-item">No history found.</div>';

                 let pasaloInfo = `<p><strong>Pasalo:</strong> <span class="badge bg-secondary">No</span></p>`;
                 if (Number(property.is_pasalo) === 1) {
                     pasaloInfo = `<p><strong>Pasalo:</strong> <span class="badge bg-warning">Yes</span></p>
                                  <p><strong>Assumed By:</strong> ${this.sanitizeHTML(property.assumed_by_name || 'N/A')}</p>`;
                 }

                 let developerInfo = '';
                 if (Number(property.acquired_by_developer) === 1) {
                     developerInfo = `<div class="alert alert-info py-2 px-3 mt-2 mb-0"><i class="bi bi-building-gear me-2"></i><strong>Acquired by Developer</strong><br><small>This property was foreclosed and acquired by the subdivision developer. HOA dues are paid by the developer.</small></div>`;
                 }
                 
                 container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <div>
                           <h1 class="h3 mb-0">Property: Block ${property.block} Lot ${property.lot}</h1>
                           <small class="text-muted">Owner: ${this.sanitizeHTML(ownerName)}</small>
                        </div>
                        <div class="d-flex gap-1 align-items-center">
                            <a href="resources/properties-guide.html#property-details" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
                            <a href="#/properties" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back to List</a>
                        </div>
                    </div>
                    
                    <!-- Quick Actions Bar -->
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <button class="btn btn-sm btn-outline-primary view-soa-btn" data-id="${id}"><i class="bi bi-file-earmark-text me-1"></i>View SOA</button>
                        <a href="#/property-arrears/${id}" class="btn btn-sm btn-outline-warning"><i class="bi bi-journal-plus me-1"></i>Manage Arrears</a>
                        ${this.hasAccess('pos') && this.isModuleEnabled('payments') ? `<a href="#/pos" class="btn btn-sm btn-outline-success"><i class="bi bi-credit-card me-1"></i>Record Payment</a>` : ''}
                        ${isDelinquent ? `<button class="btn btn-sm btn-outline-danger" id="delinquent-letter-btn" data-id="${id}"><i class="bi bi-envelope-exclamation me-1"></i>Delinquent Letter</button>` : ''}
                        ${isDelinquent ? `<button class="btn btn-sm btn-outline-warning" id="send-reminder-btn" data-id="${id}"><i class="bi bi-bell me-1"></i>Send Reminder</button>` : ''}
                        <button class="btn btn-sm btn-outline-secondary" onclick="App.exportPropertySummary(${id})"><i class="bi bi-download me-1"></i>Export Summary</button>

                    </div>

                    ${isDelinquent ? `
                    <div class="alert alert-danger d-flex align-items-center" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-3 fs-4"></i>
                        <div>
                            <h5 class="alert-heading mb-1">Account is Delinquent</h5>
                            This account has an outstanding balance for 4+ months totaling <strong>${this.formatCurrency(total_arrears)}</strong>.
                        </div>
                    </div>` : ''}

                    <!-- Account Summary Strip -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <div class="card text-center p-3 ${total_arrears > 0 ? 'border-danger' : 'border-success'}">
                                <div class="text-muted small">Outstanding Balance</div>
                                <div class="fs-4 fw-bold ${total_arrears > 0 ? 'text-danger' : 'text-success'}">${this.formatCurrency(total_arrears)}</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center p-3">
                                <div class="text-muted small">Total Payments</div>
                                <div class="fs-4 fw-bold text-primary">${this.formatCurrency(payments.reduce((s, p) => s + parseFloat(p.amount || 0), 0))}</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center p-3">
                                <div class="text-muted small">Advance Credit</div>
                                <div class="fs-4 fw-bold text-info">${this.formatCurrency(advance_credit || 0)}</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card text-center p-3">
                                <div class="text-muted small">Standing</div>
                                <div class="fs-5 fw-bold"><span class="badge bg-${isDelinquent ? 'danger' : (total_arrears > 0 ? 'warning' : 'success')} fs-6">${isDelinquent ? 'Delinquent' : (total_arrears > 0 ? 'With Balance' : 'Good Standing')}</span></div>
                            </div>
                        </div>
                    </div>

                    <!-- Section Tabs -->
                    <ul class="nav nav-tabs mt-3" id="propDetailTabs" role="tablist" style="border-bottom:2px solid #e2e8f0;">
                        <li class="nav-item" role="presentation"><button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-overview" type="button" role="tab"><i class="bi bi-person-vcard me-1"></i>Overview</button></li>
                        ${this.isModuleEnabled('payments') ? `<li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-payments" type="button" role="tab"><i class="bi bi-receipt me-1"></i>Payments</button></li>` : ''}
                        ${this.isModuleEnabled('violations') ? `<li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-fines" type="button" role="tab"><i class="bi bi-exclamation-triangle me-1"></i>Fines</button></li>` : ''}
                        ${this.isModuleEnabled('payments') ? `<li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-collections" type="button" role="tab"><i class="bi bi-cash-stack me-1"></i>Collections</button></li>` : ''}
                        <li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-tenants" type="button" role="tab"><i class="bi bi-people me-1"></i>Tenants</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-activity" type="button" role="tab"><i class="bi bi-clock-history me-1"></i>Activity</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#propTab-services" type="button" role="tab"><i class="bi bi-link-45deg me-1"></i>Services</button></li>
                    </ul>
                    <div class="tab-content mt-3" id="propDetailTabContent">
                        <!-- Overview Tab -->
                        <div class="tab-pane fade show active" id="propTab-overview" role="tabpanel">
                            <div class="row g-4">
                                <div class="col-lg-4">
                                    <div class="card h-100 shadow-sm">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <strong><i class="bi bi-person-vcard me-2"></i>Owner Information</strong>
                                        </div>
                                        <div class="card-body details-card-body">
                                            <p><strong>Name:</strong> ${this.sanitizeHTML(ownerName)}</p>
                                            <p><strong>Email:</strong> ${property.email || 'N/A'}</p>
                                            <p><strong>Phone:</strong> ${property.phone || 'N/A'}</p>
                                            <p><strong>Move-in Date:</strong> ${property.move_in_date || 'N/A'}</p>
                                            <p><strong>Acceptance Date:</strong> ${property.buyers_acceptance_date || 'N/A'}</p>
                                            ${pasaloInfo}
                                            ${developerInfo}
                                            <hr class="my-2">
                                            <p class="mb-1"><strong>House Model:</strong> ${this.sanitizeHTML(property.model || 'N/A')}</p>
                                            <p class="mb-1"><strong>Lot Area:</strong> ${property.lot_area ? property.lot_area + ' sqm' : 'N/A'}</p>
                                            <p class="mb-0"><strong>Membership Fee:</strong> ${Number(property.membership_fee_paid) === 1 ? `<span class="badge bg-success">Paid</span>${property.membership_fee_paid_date ? ' <span class="text-muted small">on ' + property.membership_fee_paid_date + '</span>' : ''}` : '<span class="badge bg-secondary">Unpaid</span>'}</p>
                                        </div>
                                        <div class="card-footer d-grid">
                                            <button class="btn btn-secondary edit-btn" data-id="${id}"><i class="bi bi-pencil-square me-2"></i>Edit Details</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-lg-8">
                                     <div class="card h-100 shadow-sm">
                                        <div class="card-header"><strong><i class="bi bi-cash-stack me-2"></i>Financials</strong></div>
                                        <div class="card-body">
                                            <div class="mb-3">
                                                <h6 class="card-subtitle mb-1 text-muted">Total Arrears</h6>
                                                <p class="card-text fs-2 fw-bold ${total_arrears > 0 ? 'text-danger' : 'text-success'} mb-0">${this.formatCurrency(total_arrears)}</p>
                                            </div>
                                            <h6 class="mt-4">Arrears / Dues Ledger</h6>
                                            <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                                                <table class="table table-sm table-hover mb-0">
                                                    <thead><tr><th scope="col">Period</th><th scope="col" class="text-end">Billed</th><th scope="col" class="text-end">Paid</th><th scope="col" class="text-end">Balance</th><th scope="col">Status</th></tr></thead>
                                                    <tbody>${arrearRows}</tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Payments Tab -->
                        <div class="tab-pane fade" id="propTab-payments" role="tabpanel">
                            ${bh ? (() => {
                                const styles = {
                                    'Excellent': { bg: '#d1fae5', color: '#065f46', icon: 'star-fill', border: '#a7f3d0' },
                                    'Good':      { bg: '#dbeafe', color: '#1e40af', icon: 'hand-thumbs-up-fill', border: '#bfdbfe' },
                                    'At Risk':   { bg: '#fef3c7', color: '#92400e', icon: 'exclamation-triangle-fill', border: '#fde68a' },
                                    'Habitual':  { bg: '#fed7aa', color: '#9a3412', icon: 'arrow-repeat', border: '#fdba74' },
                                    'Chronic':   { bg: '#fecaca', color: '#991b1b', icon: 'x-octagon-fill', border: '#fca5a5' },
                                    'New':       { bg: '#f3f4f6', color: '#374151', icon: 'clock-history', border: '#d1d5db' }
                                };
                                const s = styles[bh.behavior] || styles['New'];
                                const explanations = {
                                    'Excellent': 'This account has zero delinquency episodes and pays on time ≥90% of the time.',
                                    'Good': 'This account has no delinquency episodes but pays on time less than 90%.',
                                    'At Risk': 'This account has 1 delinquency episode or is currently 2-3 months behind.',
                                    'Habitual': 'This account has 2 or more delinquency episodes (4+ consecutive unpaid months each).',
                                    'Chronic': 'This account has 3+ delinquency episodes or is currently delinquent with 2+ prior episodes.',
                                    'New': 'This account has fewer than 3 months of billing history.'
                                };
                                const streakAlert = bh.currentStreak >= 2 
                                    ? `<div class="alert alert-warning py-2 px-3 mt-2 mb-0 small"><i class="bi bi-exclamation-circle me-1"></i>Currently <strong>${bh.currentStreak} consecutive months</strong> unpaid</div>` 
                                    : '';
                                const timelineBoxes = (bh.timeline || []).slice(-24).map(t => 
                                    `<div title="${this.sanitizeHTML(t.label)}: ${t.status}" style="width:18px;height:18px;border-radius:3px;background:${t.status === 'paid' ? '#22c55e' : '#ef4444'};display:inline-block;margin:1px;cursor:default" data-bs-toggle="tooltip" data-bs-title="${this.sanitizeHTML(t.label)}"></div>`
                                ).join('');
                                return `
                                <div class="card shadow-sm mb-4" style="border-top:3px solid ${s.border}">
                                    <div class="card-header d-flex justify-content-between align-items-center">
                                        <strong><i class="bi bi-graph-up-arrow me-2"></i>Payment Behavior Analysis</strong>
                                        <span class="badge" style="background:${s.bg};color:${s.color};font-size:0.8rem;padding:0.35rem 0.65rem"><i class="bi bi-${s.icon} me-1"></i>${bh.behavior}</span>
                                    </div>
                                    <div class="card-body">
                                        <div class="row g-3 mb-3">
                                            <div class="col-6 col-md-3 text-center">
                                                <div class="fw-bold fs-5 text-success">${bh.paidCount}</div>
                                                <div class="text-muted small">Months Paid</div>
                                            </div>
                                            <div class="col-6 col-md-3 text-center">
                                                <div class="fw-bold fs-5 text-danger">${bh.unpaidCount}</div>
                                                <div class="text-muted small">Months Unpaid</div>
                                            </div>
                                            <div class="col-6 col-md-3 text-center">
                                                <div class="fw-bold fs-5" style="color:${bh.delinqEpisodes > 0 ? '#ef4444' : '#22c55e'}">${bh.delinqEpisodes}</div>
                                                <div class="text-muted small">Delinquency Episodes</div>
                                            </div>
                                            <div class="col-6 col-md-3 text-center">
                                                <div class="fw-bold fs-5" style="color:${bh.onTimeRate >= 80 ? '#22c55e' : bh.onTimeRate >= 50 ? '#f59e0b' : '#ef4444'}">${bh.onTimeRate}%</div>
                                                <div class="text-muted small">On-Time Rate</div>
                                            </div>
                                        </div>
                                        ${streakAlert}
                                        <p class="text-muted small mt-2 mb-2"><i class="bi bi-info-circle me-1"></i>${explanations[bh.behavior] || ''}</p>
                                        ${bh.timeline && bh.timeline.length > 0 ? `
                                        <div class="mt-3">
                                            <h6 class="small fw-bold mb-2"><i class="bi bi-calendar3 me-1"></i>Monthly Billing Timeline <span class="text-muted fw-normal">(last ${Math.min(24, bh.timeline.length)} months)</span></h6>
                                            <div class="d-flex flex-wrap gap-0">${timelineBoxes}</div>
                                            <div class="d-flex gap-3 mt-1">
                                                <span class="small text-muted"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#22c55e;margin-right:3px"></span>Paid</span>
                                                <span class="small text-muted"><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:#ef4444;margin-right:3px"></span>Unpaid</span>
                                            </div>
                                        </div>` : ''}
                                    </div>
                                </div>`;
                            })() : ''}
                            <div class="row g-4">
                                <div class="col-lg-7">
                                    <div class="card shadow-sm">
                                        <div class="card-header"><strong><i class="bi bi-receipt me-2"></i>Payment History</strong></div>
                                        <div class="table-responsive" style="max-height: 400px;">
                                            <table class="table table-hover mb-0">
                                                <thead><tr><th scope="col">Date</th><th scope="col">Type</th><th scope="col">Receipt #</th><th scope="col" class="text-end">Amount</th></tr></thead>
                                                <tbody>${paymentRows}</tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-lg-5">
                                    <div class="card shadow-sm">
                                        <div class="card-header"><strong><i class="bi bi-clock-history me-2"></i>Property Timeline</strong></div>
                                        <div class="list-group list-group-flush" style="max-height: 400px; overflow-y: auto;">
                                            ${historyRows}
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <!-- Fines Tab -->
                        <div class="tab-pane fade" id="propTab-fines" role="tabpanel"><div id="propTab-fines-content"><div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Loading...</div></div></div>
                        <!-- Collections Tab -->
                        <div class="tab-pane fade" id="propTab-collections" role="tabpanel"><div id="propTab-collections-content"><div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Loading...</div></div></div>
                        <!-- Tenants Tab -->
                        <div class="tab-pane fade" id="propTab-tenants" role="tabpanel"><div id="propTab-tenants-content"><div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Loading...</div></div></div>
                        <!-- Activity Tab -->
                        <div class="tab-pane fade" id="propTab-activity" role="tabpanel"><div id="propTab-activity-content"><div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Loading...</div></div></div>
                        <!-- Services Tab -->
                        <div class="tab-pane fade" id="propTab-services" role="tabpanel"><div id="propTab-services-content"><div class="text-center py-4"><div class="spinner-border spinner-border-sm text-primary"></div> Loading...</div></div></div>
                    </div>`;

                container.querySelectorAll('.prop-receipt-btn').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        if (!btn.dataset.paymentId) return;
                        this.showPaymentReceiptModal(btn.dataset.paymentId, btn.dataset.bond === '1', false);
                    });
                });

                // Load enhanced tab content
                const tabLoaded = { fines: false, collections: false, tenants: false, activity: false, services: false };
                const loadTabContent = async (tab) => {
                    if (tab === 'fines' && !tabLoaded.fines) {
                        tabLoaded.fines = true;
                        const el = document.getElementById('propTab-fines-content');
                        if (el && this.renderPropertyFinesSection) await this.renderPropertyFinesSection(el, id);
                    } else if (tab === 'collections' && !tabLoaded.collections) {
                        tabLoaded.collections = true;
                        const el = document.getElementById('propTab-collections-content');
                        if (el && this.renderPropertyCollectionHistory) await this.renderPropertyCollectionHistory(el, id);
                    } else if (tab === 'tenants' && !tabLoaded.tenants) {
                        tabLoaded.tenants = true;
                        const el = document.getElementById('propTab-tenants-content');
                        if (el && this.renderPropertyTenantSection) await this.renderPropertyTenantSection(el, id);
                    } else if (tab === 'activity' && !tabLoaded.activity) {
                        tabLoaded.activity = true;
                        const el = document.getElementById('propTab-activity-content');
                        if (el && this.renderPropertyActivityLog) await this.renderPropertyActivityLog(el, id);
                        this.addTimelineStyles?.();
                    } else if (tab === 'services' && !tabLoaded.services) {
                        tabLoaded.services = true;
                        const el = document.getElementById('propTab-services-content');
                        if (el && this._psRenderPropertyCard) {
                            el.innerHTML = await this._psRenderPropertyCard(id);
                            el.querySelectorAll('.ps-prop-assign-btn').forEach(btn => {
                                // @ts-ignore
                                btn.addEventListener('click', () => this._psShowAssignModal(parseInt(btn.dataset.property, 10)));
                            });
                        }
                    }
                };

                // Lazy load tabs on click
                document.querySelectorAll('#propDetailTabs button[data-bs-toggle="tab"]').forEach(tabBtn => {
                    tabBtn.addEventListener('shown.bs.tab', (e) => {
                        // @ts-ignore
                        const target = e.target.getAttribute('data-bs-target');
                        if (target === '#propTab-fines') loadTabContent('fines');
                        else if (target === '#propTab-collections') loadTabContent('collections');
                        else if (target === '#propTab-tenants') loadTabContent('tenants');
                        else if (target === '#propTab-activity') loadTabContent('activity');
                        else if (target === '#propTab-services') loadTabContent('services');
                    });
                });

                // Enhanced sections: fines, collections, tenant info, activity log (lazy-loaded via tabs)
                // AI Insights
                // @ts-ignore
                try { const _pd = document.getElementById('propdetails-ai-panel'); if (_pd && window.HOAInsights) _pd.innerHTML = HOAInsights.propertyDetails(detailsResult.data) || ''; } catch(e) { console.warn('AI PropDetails:', e); }
            };

App.exportPropertySummary = async function (propertyId) {
                const result = await this.api('get_property_details', { id: propertyId }, 'GET', false);
                if (!result) return;
                const { property, payments, arrears, total_arrears } = result.data;
                const ownerName = `${property.first_name || ''} ${property.last_name || ''}`.trim();
                
                // Export arrears + payments as CSV
                const lines = [
                    `"Property Summary: Block ${property.block} Lot ${property.lot}"`,
                    `"Owner: ${ownerName}"`,
                    `"Outstanding Balance: ${total_arrears}"`,
                    '',
                    '"--- ARREARS LEDGER ---"',
                    '"Period","Amount","Paid","Remaining","Status"'
                ];
                arrears.forEach(a => {
                    lines.push(`"${a.period_label}","${a.amount}","${a.amount_paid}","${a.remaining_balance}","${a.remaining_balance <= 0 ? 'Paid' : 'Unpaid'}"`);
                });
                lines.push('', '"--- PAYMENT HISTORY ---"', '"Date","Type","Receipt Type","Receipt #","Amount"');
                payments.forEach(p => {
                    const rType = p.receipt_type || (p.payment_type?.includes('bond') ? 'AR' : 'OR');
                    lines.push(`"${p.payment_date}","${p.payment_type}","${rType}","${p.or_number || ''}","${p.amount}"`);
                });
                const blob = new Blob(['\ufeff' + lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = `property_block${property.block}_lot${property.lot}_summary.csv`;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            };

App.exportPropertiesToExcel = function () {
                if (typeof XLSX === 'undefined') { App.notify.warning('Excel library not loaded. Please refresh the page.'); return; }
                const data = (this.propertiesState.allData || []).filter(d => !d._isGroupHeader);
                if (!data.length) { App.notify.warning('No properties to export.'); return; }

                // Build active filters description
                const activeFilters = [];
                const st = this.propertiesState;
                if (st.filterStanding !== 'all' && st.filterStanding !== 'billable') activeFilters.push(`Standing: ${st.filterStanding === 'good' ? 'Good Standing' : st.filterStanding === 'delinquent' ? 'Delinquent' : st.filterStanding === 'on_terms' ? 'On Terms' : 'N/A'}`);
                if (st.filterStanding === 'billable') activeFilters.push('Hiding non-billable lots');
                if (st.filterStatus !== 'all') activeFilters.push(`Property Status: ${st.filterStatus}`);
                if (st.filterMembership !== 'all') activeFilters.push(`Membership: ${st.filterMembership === 'paid' ? 'Paid' : 'Unpaid'}`);
                if (st.filterAdvance !== 'all') activeFilters.push(`Advance: ${st.filterAdvance === 'yes' ? 'With Advance' : 'No Advance'}`);
                if (st.filterBalance !== 'all') activeFilters.push(`Balance: ${st.filterBalance === 'with_balance' ? 'With Balance' : 'No Balance'}`);
                if (st.filterPasalo !== 'all') activeFilters.push(`Pasalo: ${st.filterPasalo}`);
                if (st.filterMovedIn !== 'all') activeFilters.push(`Moved In: ${st.filterMovedIn}`);
                if (st.filterDeveloper !== 'all') activeFilters.push(`Developer-Acquired: ${st.filterDeveloper}`);

                // Summary statistics
                const totalProps = data.length;
                const delinquentProps = data.filter(p => (p.standing_clean || p.standing || '').startsWith('Delinquent'));
                const goodProps = data.filter(p => p.standing === 'Good Standing');
                const naProps = data.filter(p => p.standing === 'N/A');
                const advanceProps = data.filter(p => (p.advance_payment || 0) > 0);
                const developerProps = data.filter(p => Number(p.acquired_by_developer) === 1);
                const totalArrears = data.reduce((s, p) => s + (parseFloat(p.total_arrears) || 0), 0);
                const totalAdvance = data.reduce((s, p) => s + (parseFloat(p.advance_payment) || 0), 0);

                // Build header rows (report title + metadata)
                const headerRows = [
                    [`${(this.settings && this.settings.company_name) || 'HOA'} \u2014 Property Report`],
                    [`Generated: ${new Date().toLocaleString()}`],
                    [activeFilters.length ? `Filters Applied: ${activeFilters.join(' | ')}` : 'Filters Applied: None (All Properties)'],
                    [],
                    ['SUMMARY'],
                    [`Total Properties: ${totalProps}`, '', `Delinquent: ${delinquentProps.length}`, '', `Good Standing: ${goodProps.length}`, '', `N/A: ${naProps.length}`],
                    [`Total Outstanding: PHP ${totalArrears.toLocaleString('en-PH', {minimumFractionDigits: 2})}`, '', `Total Advance: PHP ${totalAdvance.toLocaleString('en-PH', {minimumFractionDigits: 2})}`, '', `With Advance: ${advanceProps.length}`, '', `Developer-Acquired: ${developerProps.length}`],
                    []
                ];

                // Table column headers
                const colHeaders = [
                    'Block', 'Lot', 'Owner Name', 'Property Status', 'Payment Standing',
                    'Unpaid Months', 'Outstanding Balance (PHP)', 'Advance Payment (PHP)',
                    'Lot Area (sqm)', 'Membership Fee', 'Pasalo', 'Assumed By',
                    'Acquired by Developer', 'Move-in Date', 'Acceptance Date',
                    'Email', 'Phone', 'House Model'
                ];

                // Table data rows
                const tableRows = data.map(p => {
                    const standing = (p.standing_clean || p.standing || 'N/A');
                    return [
                        p.block,
                        p.lot,
                        `${p.first_name || ''} ${p.last_name || ''}`.trim() || 'N/A',
                        p.status || '',
                        standing,
                        p.unpaid_arrear_months || 0,
                        parseFloat(p.total_arrears) || 0,
                        parseFloat(p.advance_payment) || 0,
                        p.lot_area || '',
                        Number(p.membership_fee_paid) === 1 ? 'Paid' : 'Unpaid',
                        Number(p.is_pasalo) === 1 ? 'Yes' : 'No',
                        p.assumed_by_name || '',
                        Number(p.acquired_by_developer) === 1 ? 'Yes' : 'No',
                        p.move_in_date || '',
                        p.buyers_acceptance_date || '',
                        p.email || '',
                        p.phone || '',
                        p.model || ''
                    ];
                });

                // Combine all rows
                const allRows = [...headerRows, colHeaders, ...tableRows];
                const ws = XLSX.utils.aoa_to_sheet(allRows);

                // Set column widths for readability
                ws['!cols'] = [
                    { wch: 7 },   // Block
                    { wch: 7 },   // Lot
                    { wch: 28 },  // Owner Name
                    { wch: 16 },  // Property Status
                    { wch: 18 },  // Payment Standing
                    { wch: 14 },  // Unpaid Months
                    { wch: 22 },  // Outstanding Balance
                    { wch: 22 },  // Advance Payment
                    { wch: 14 },  // Lot Area
                    { wch: 14 },  // Membership Fee
                    { wch: 8 },   // Pasalo
                    { wch: 22 },  // Assumed By
                    { wch: 20 },  // Dev Acquired
                    { wch: 14 },  // Move-in Date
                    { wch: 16 },  // Acceptance Date
                    { wch: 26 },  // Email
                    { wch: 16 },  // Phone
                    { wch: 16 }   // Model
                ];

                // Merge cells for the title row
                // @ts-ignore
                ws['!merges'] = [
                    { s: { r: 0, c: 0 }, e: { r: 0, c: 5 } },  // Title
                    { s: { r: 1, c: 0 }, e: { r: 1, c: 5 } },  // Date
                    { s: { r: 2, c: 0 }, e: { r: 2, c: 10 } }, // Filters
                    { s: { r: 4, c: 0 }, e: { r: 4, c: 1 } },  // SUMMARY label
                ];

                // Format number columns as currency in the data area
                const dataStartRow = headerRows.length + 1; // +1 for column headers
                for (let r = dataStartRow; r < allRows.length; r++) {
                    const balCell = XLSX.utils.encode_cell({ r, c: 6 });
                    const advCell = XLSX.utils.encode_cell({ r, c: 7 });
                    if (ws[balCell]) ws[balCell].t = 'n';
                    if (ws[advCell]) ws[advCell].t = 'n';
                }

                const wb = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(wb, ws, 'Properties');
                
                const dateStr = new Date().toISOString().slice(0, 10);
                const filterSuffix = activeFilters.length ? '_filtered' : '';
                XLSX.writeFile(wb, `HOA_Properties_${dateStr}${filterSuffix}.xlsx`);
                this.showNotification('Excel file exported successfully.', 'success');
            };

App.showEditPropertyModal = async function (propertyId) {
				const ownersData = await this.api('get_data', { type: 'owners' }, 'GET');
				const propResult = await this.api('get_property_details', { id: propertyId }, 'GET');
				if (!ownersData || !propResult) return;

				const { property } = propResult.data;
				const isSuperAdmin = this.user?.role === 'superadmin';
				// Delete lives here only (superadmin, and only a lot with nothing attached; the server decides).
				const canDelete = isSuperAdmin && this.hasAccess('properties_delete');
				const ownerOptions = ownersData.data.map(o => `<option value="${o.id}" ${String(property.owner_id) === String(o.id) ? 'selected' : ''}>${this.sanitizeHTML(o.last_name)}, ${this.sanitizeHTML(o.first_name)}</option>`).join('');
				const statusOptions = this.buildLookupOptionsHTML('property_status', property.status);

				const superAdminSection = isSuperAdmin ? `
					<div class="col-12 mt-3">
						<div class="card border-warning">
							<div class="card-header bg-warning bg-opacity-10 py-2 d-flex align-items-center gap-2">
								<i class="bi bi-shield-lock text-warning"></i>
								<strong class="text-warning small">Superadmin \u2014 Property Details</strong>
							</div>
							<div class="card-body">
								<div class="row g-3">
									<div class="col-md-4">
										<label class="form-label">Block</label>
										<input type="number" class="form-control" name="block" value="${property.block || ''}" min="1">
									</div>
									<div class="col-md-4">
										<label class="form-label">Lot</label>
										<input type="number" class="form-control" name="lot" value="${property.lot || ''}" min="1">
									</div>
									<div class="col-md-4">
										<label class="form-label">Lot Area (sqm)</label>
										<input type="number" class="form-control" name="lot_area" value="${property.lot_area || ''}" step="0.01" min="0">
									</div>
									<div class="col-12">
										<label class="form-label">House Model</label>
										<input type="text" class="form-control" name="model" value="${this.sanitizeHTML(property.model || '')}">
									</div>
									<div class="col-12">
										<div class="form-check">
											<input class="form-check-input" type="checkbox" name="sms_notifications" id="sms_notif_modal" ${Number(property.sms_notifications) === 1 ? 'checked' : ''}>
											<label class="form-check-label" for="sms_notif_modal">Enable SMS Notifications for this property</label>
										</div>
									</div>
									<div class="col-12"><hr class="my-1"><p class="small text-muted mb-2 fw-semibold">Membership Fee</p></div>
									<div class="col-md-4">
										<div class="form-check mt-2">
											<input class="form-check-input" type="checkbox" name="membership_fee_paid" id="memfee_paid_modal" ${Number(property.membership_fee_paid) === 1 ? 'checked' : ''}>
											<label class="form-check-label" for="memfee_paid_modal">Fee Paid</label>
										</div>
									</div>
									<div class="col-md-4">
										<label class="form-label">Date Paid</label>
										<input type="date" class="form-control" name="membership_fee_paid_date" value="${property.membership_fee_paid_date || ''}">
									</div>
									<div class="col-md-4">
										<label class="form-label">OR Number</label>
										<input type="text" class="form-control" name="membership_fee_or_number" value="${this.sanitizeHTML(property.membership_fee_or_number || '')}">
									</div>
								</div>
							</div>
						</div>
					</div>` : '';

				const body = `
					<form id="edit-property-form">
						<input type="hidden" name="id" value="${property.id}">
						<div class="row g-3">
							<div class="col-12"><label class="form-label">Owner</label><select class="form-select" name="owner_id"><option value="">-- None --</option>${ownerOptions}</select></div>
							<div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status" required>${statusOptions}</select></div>
							<div class="col-md-6"><label class="form-label">Move-in Date</label><input type="date" class="form-control" name="move_in_date" value="${property.move_in_date || ''}"></div>
							<div class="col-md-6"><label class="form-label">Buyer's Acceptance Date</label><input type="date" class="form-control" name="buyers_acceptance_date" id="edit-acceptance-date" value="${property.buyers_acceptance_date || ''}">
							<div id="billing-floor-note" class="mt-1 small" style="font-size:0.78rem"></div>
						</div>
							<div class="col-md-6 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_pasalo" id="is_pasalo_modal" ${Number(property.is_pasalo) === 1 ? 'checked' : ''}><label class="form-check-label" for="is_pasalo_modal">This property is "Pasalo"</label></div></div>
							<div class="col-12" id="assumed_by_name_container_modal" style="display: ${Number(property.is_pasalo) === 1 ? 'block' : 'none'};"><label class="form-label">Assumed By Name</label><input type="text" class="form-control" name="assumed_by_name" value="${this.sanitizeHTML(property.assumed_by_name || '')}"></div>
							<div class="col-12">
								<div class="card border-info mt-1">
									<div class="card-body py-2 px-3">
										<div class="form-check">
											<input class="form-check-input" type="checkbox" name="acquired_by_developer" id="acquired_dev_modal" ${Number(property.acquired_by_developer) === 1 ? 'checked' : ''}>
											<label class="form-check-label" for="acquired_dev_modal"><strong>Acquired by Developer</strong></label>
										</div>
										<small class="text-muted d-block mt-1">Check this if the property was foreclosed and subsequently acquired by the subdivision developer. The developer pays HOA dues on behalf of this property.</small>
									</div>
								</div>
							</div>
							${superAdminSection}
						</div>
					</form>`;
				
				this.renderModal({
					id: 'edit-property-modal', 
					title: `Edit Block ${property.block} Lot ${property.lot}`, 
					body, 
					footer: `${canDelete ? '<button type="button" class="btn btn-outline-danger me-auto" id="edit-property-delete-btn"><i class="bi bi-trash me-1"></i>Delete property</button>' : ''}<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button><button type="submit" form="edit-property-form" class="btn btn-primary">Save Changes</button>`
				});

				const formEl = document.getElementById('edit-property-form');
				
				const pasaloCheckbox = document.getElementById('is_pasalo_modal');
				if(pasaloCheckbox) {
					pasaloCheckbox.addEventListener('change', (e) => {
						// @ts-ignore
						document.getElementById('assumed_by_name_container_modal').style.display = e.target.checked ? 'block' : 'none';
					});
				}

				// ── Billing floor live indicator ──────────────────────────────
				const _updateBillingFloor = () => {
					const noteEl = document.getElementById('billing-floor-note');
					const dateEl = document.getElementById('edit-acceptance-date');
					if (!noteEl || !dateEl) return;
					// @ts-ignore
					const acceptVal = dateEl.value;
					const hoaYear  = parseInt(this.settings?.hoa_billing_start_year  || 0);
					const hoaMonth = parseInt(this.settings?.hoa_billing_start_month || 0);
					if (!acceptVal || !hoaYear) {
						noteEl.innerHTML = '';
						return;
					}
					const [aYear, aMonth] = acceptVal.split('-').map(Number);
					const acceptYM = aYear * 100 + aMonth;
					const hoaYM    = hoaYear * 100 + hoaMonth;
					const monthNames = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
					if (acceptYM >= hoaYM) {
						noteEl.innerHTML = `<span class="text-success"><i class="bi bi-check-circle me-1"></i>Billing starts <strong>${monthNames[aMonth]} ${aYear}</strong> (from acceptance date).</span>`;
					} else {
						noteEl.innerHTML = `<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Acceptance pre-dates HOA start. Billing will begin <strong>${monthNames[hoaMonth]} ${hoaYear}</strong> (HOA establishment date), per RA 9904 billing floor rule.</span>`;
					}
				};
				const acceptDateEl = document.getElementById('edit-acceptance-date');
				if (acceptDateEl) {
					acceptDateEl.addEventListener('input', _updateBillingFloor);
					_updateBillingFloor(); // run once on open
				}

				formEl.addEventListener('submit', this.handleSaveProperty.bind(this));
				document.getElementById('edit-property-delete-btn')?.addEventListener('click', () => this.handleDeleteProperty(property));
			};

/**
 * Delete a lot (superadmin, nothing attached). The server is the authority and says what is still attached;
 * this only asks first and shows the answer where the officer is looking (the modal hides the page alert).
 */
App.handleDeleteProperty = async function (property) {
	if (!(this.user && this.user.role === 'superadmin') || !this.hasAccess('properties_delete')) return;
	const label = `Block ${property.block} Lot ${property.lot}`;
	if (property.owner_id) {
		this.showNotification(`${this.sanitizeHTML(label)} has an owner assigned. Remove the owner first: a lot with an owner cannot be deleted.`, 'warning');
		return;
	}
	const ok = await App.notify.confirm(`Delete ${label}?\n\nOnly a lot with nothing attached can be deleted (no owner, payments, dues, tickets or other records). This cannot be undone.`);
	if (!ok) return;
	this._lastApiError = null;
	const res = await this.api('delete_property', { id: property.id }, 'POST');
	if (!res) {
		document.getElementById('page-inline-alert')?.remove();   // it would sit behind the open dialog
		this.showNotification(this.sanitizeHTML(this._lastApiError || `${label} could not be deleted.`), 'danger');
		return;
	}
	this.hideModalAndRefresh('edit-property-modal', res.message, 'properties');
};

App.showAddPropertyModal = async function () {
                // Load owners + settings for the form
                const [ownersData, settingsData] = await Promise.all([
                    this.api('get_data', { type: 'owners' }, 'GET'),
                    this.api('get_settings', {}, 'GET'),
                ]);
                const owners = ownersData?.data || [];
                const settings = settingsData?.settings || this.settings || {};
                const billingMode = settings.dues_billing_mode || 'per_sqm';
                const isFlat = billingMode === 'flat_rate';
                const statusOptions = this.buildLookupOptionsHTML('property_status', 'Vacant');

                const ownerOptions = owners.map(o =>
                    `<option value="${o.id}">${this.sanitizeHTML(o.last_name)}, ${this.sanitizeHTML(o.first_name)}</option>`
                ).join('');

                const modalHTML = `
                <div class="modal fade" id="add-property-modal" tabindex="-1" data-bs-backdrop="static">
                  <div class="modal-dialog modal-lg modal-dialog-scrollable">
                    <div class="modal-content">
                      <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-house-add me-2"></i>Add New Property</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                      </div>
                      <div class="modal-body">

                        <!-- STEP 1: Property Info -->
                        <h6 class="text-muted fw-semibold mb-2 small text-uppercase">Property Details</h6>
                        <div class="row g-3 mb-3">
                          <div class="col-md-3">
                            <label class="form-label">Block <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="ap-block" min="1" placeholder="e.g. 5">
                            <div class="invalid-feedback" id="ap-block-err"></div>
                          </div>
                          <div class="col-md-3">
                            <label class="form-label">Lot <span class="text-danger">*</span></label>
                            <input type="number" class="form-control" id="ap-lot" min="1" placeholder="e.g. 12">
                            <div class="invalid-feedback" id="ap-lot-err"></div>
                          </div>
                          <div class="col-md-3">
                            <label class="form-label">Lot Area (sqm)${!isFlat ? ' <span class="text-danger">*</span>' : ''}</label>
                            <input type="number" class="form-control" id="ap-lot-area" min="0" step="0.01" placeholder="e.g. 120.50" ${isFlat ? '' : 'required'}>
                          </div>
                          <div class="col-md-3">
                            <label class="form-label">Model / Type</label>
                            <input type="text" class="form-control" id="ap-model" maxlength="100" placeholder="e.g. Townhouse">
                          </div>
                          <div class="col-md-6">
                            <label class="form-label">Status</label>
                            <select class="form-select" id="ap-status">${statusOptions}</select>
                          </div>
                          <div class="col-md-6 d-flex align-items-center gap-4 pt-2">
                            <div class="form-check">
                              <input class="form-check-input" type="checkbox" id="ap-is-pasalo">
                              <label class="form-check-label" for="ap-is-pasalo">Pasalo</label>
                            </div>
                            <div class="form-check">
                              <input class="form-check-input" type="checkbox" id="ap-dev-acq">
                              <label class="form-check-label" for="ap-dev-acq">Acquired by Developer</label>
                            </div>
                          </div>
                          <div class="col-12" id="ap-assumed-row" style="display:none">
                            <label class="form-label">Assumed By (Name)</label>
                            <input type="text" class="form-control" id="ap-assumed-by" placeholder="Full name of assuming party">
                          </div>
                        </div>

                        <hr class="my-3">

                        <!-- STEP 2: Owner -->
                        <h6 class="text-muted fw-semibold mb-2 small text-uppercase">Owner Assignment <span class="text-muted fw-normal">(optional)</span></h6>
                        <div class="row g-2 mb-3 align-items-end">
                          <div class="col">
                            <label class="form-label">Select Existing Owner</label>
                            <select class="form-select" id="ap-owner-id">
                              <option value="">— No owner yet —</option>
                              ${ownerOptions}
                            </select>
                          </div>
                          <div class="col-auto">
                            <button type="button" class="btn btn-outline-primary btn-sm" id="ap-quick-add-owner-btn" title="Quick Add New Owner">
                              <i class="bi bi-person-plus me-1"></i>New Owner
                            </button>
                          </div>
                        </div>

                        <hr class="my-3">

                        <!-- STEP 3: Dates -->
                        <h6 class="text-muted fw-semibold mb-2 small text-uppercase">Dates &amp; Billing</h6>
                        <div class="row g-3 mb-2">
                          <div class="col-md-6">
                            <label class="form-label">Buyer's Acceptance Date</label>
                            <input type="date" class="form-control" id="ap-acceptance-date">
                            <small class="text-muted">Setting this date will generate monthly dues from this month.</small>
                          </div>
                          <div class="col-md-6">
                            <label class="form-label">Move-in Date</label>
                            <input type="date" class="form-control" id="ap-move-in-date">
                          </div>
                        </div>

                        <!-- Arrears preview card -->
                        <div id="ap-arrears-preview" class="alert alert-info py-2 px-3 small" style="display:none">
                          <div class="d-flex align-items-center gap-2">
                            <span class="spinner-border spinner-border-sm text-primary" id="ap-preview-spinner" style="display:none"></span>
                            <span id="ap-preview-text"><i class="bi bi-calculator me-1"></i></span>
                          </div>
                        </div>

                      </div>
                      <div class="modal-footer d-flex justify-content-between align-items-center">
                        <span id="ap-save-error" class="text-danger small"></span>
                        <div class="d-flex gap-2">
                          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                          <button type="button" class="btn btn-outline-primary" id="ap-save-add-another-btn">
                            <span class="btn-label"><i class="bi bi-plus-square me-1"></i>Save &amp; Add Another</span>
                            <span class="spinner-border spinner-border-sm d-none"></span>
                          </button>
                          <button type="button" class="btn btn-primary" id="ap-save-btn">
                            <span class="btn-label"><i class="bi bi-check-lg me-1"></i>Save</span>
                            <span class="spinner-border spinner-border-sm d-none"></span>
                          </button>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Quick Add Owner mini-modal (nested, no extra backdrop) -->
                <div class="modal fade" id="ap-quick-owner-modal" tabindex="-1" data-bs-backdrop="false" style="z-index:1060">
                  <div class="modal-dialog modal-dialog-centered" style="max-width:440px">
                    <div class="modal-content shadow-lg">
                      <div class="modal-header py-2">
                        <h6 class="modal-title mb-0"><i class="bi bi-person-plus me-2"></i>Quick Add Owner</h6>
                        <button type="button" class="btn-close" id="ap-quick-owner-close"></button>
                      </div>
                      <div class="modal-body py-3">
                        <div class="row g-2">
                          <div class="col-6">
                            <label class="form-label form-label-sm">First Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-sm" id="qo-first-name">
                          </div>
                          <div class="col-6">
                            <label class="form-label form-label-sm">Last Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-sm" id="qo-last-name">
                          </div>
                          <div class="col-12">
                            <label class="form-label form-label-sm">Email</label>
                            <input type="email" class="form-control form-control-sm" id="qo-email" placeholder="optional">
                          </div>
                          <div class="col-12">
                            <label class="form-label form-label-sm">Contact Number</label>
                            <input type="text" class="form-control form-control-sm" id="qo-phone" placeholder="optional">
                          </div>
                        </div>
                        <div id="qo-error" class="text-danger small mt-2" style="display:none"></div>
                      </div>
                      <div class="modal-footer py-2 gap-2">
                        <button type="button" class="btn btn-sm btn-secondary" id="ap-quick-owner-cancel">Cancel</button>
                        <button type="button" class="btn btn-sm btn-primary" id="qo-save-btn">
                          <span class="btn-label"><i class="bi bi-check-lg me-1"></i>Add Owner</span>
                          <span class="spinner-border spinner-border-sm d-none"></span>
                        </button>
                      </div>
                    </div>
                  </div>
                </div>`;

                // Remove any stale instances
                ['add-property-modal', 'ap-quick-owner-modal'].forEach(id => {
                    const old = document.getElementById(id);
                    if (old) {
                        bootstrap.Modal.getInstance(old)?.dispose();
                        old.remove();
                    }
                });

                document.body.insertAdjacentHTML('beforeend', modalHTML);

                const mainModalEl   = document.getElementById('add-property-modal');
                const ownerModalEl  = document.getElementById('ap-quick-owner-modal');
                const mainModal     = new bootstrap.Modal(mainModalEl);
                const ownerModal    = new bootstrap.Modal(ownerModalEl, { backdrop: false, keyboard: true });

                // Clean up DOM on close to avoid orphaned backdrops
                mainModalEl.addEventListener('hidden.bs.modal', () => {
                    mainModal.dispose();
                    ownerModal.dispose();
                    mainModalEl.remove();
                    ownerModalEl.remove();
                    // Belt-and-suspenders: remove any leftover backdrops
                    document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                    document.body.classList.remove('modal-open');
                    document.body.style.overflow = '';
                    document.body.style.paddingRight = '';
                });

                mainModal.show();

                // ── Load all existing block+lot pairs for duplicate check ────
                const _existingBlockLots = new Set();
                const _blData = await this.api('get_properties', { standing: 'all', status: 'all' }, 'GET');
                if (_blData?.data) {
                    _blData.data.forEach(p => _existingBlockLots.add(`${p.block}_${p.lot}`));
                }

                // ── Pasalo toggle ────────────────────────────────────────────
                document.getElementById('ap-is-pasalo').addEventListener('change', function () {
                    // @ts-ignore
                    document.getElementById('ap-assumed-row').style.display = this.checked ? '' : 'none';
                });

                // ── Live block+lot duplicate check ───────────────────────────
                const _checkDuplicate = () => {
                    // @ts-ignore
                    const block = parseInt(document.getElementById('ap-block').value);
                    // @ts-ignore
                    const lot   = parseInt(document.getElementById('ap-lot').value);
                    const lotInput = document.getElementById('ap-lot');
                    const lotErr   = document.getElementById('ap-lot-err');
                    if (block > 0 && lot > 0 && _existingBlockLots.has(`${block}_${lot}`)) {
                        lotInput.classList.add('is-invalid');
                        lotErr.textContent = `Block ${block} Lot ${lot} already exists.`;
                        return true;
                    }
                    // Clear only if the error was a duplicate message
                    if (lotErr.textContent.includes('already exists')) {
                        lotInput.classList.remove('is-invalid');
                        lotErr.textContent = '';
                    }
                    return false;
                };
                document.getElementById('ap-block').addEventListener('input', _checkDuplicate);
                document.getElementById('ap-lot').addEventListener('input', _checkDuplicate);

                // ── Arrears preview on acceptance date change ────────────────
                let _previewTimer = null;
                const _triggerPreview = async () => {
                    // @ts-ignore
                    const bad      = document.getElementById('ap-acceptance-date').value;
                    // @ts-ignore
                    const lotArea  = parseFloat(document.getElementById('ap-lot-area').value || '0');
                    const previewEl = document.getElementById('ap-arrears-preview');
                    const textEl   = document.getElementById('ap-preview-text');
                    const spinnerEl = document.getElementById('ap-preview-spinner');

                    if (!bad) { previewEl.style.display = 'none'; return; }

                    previewEl.style.display = '';
                    spinnerEl.style.display = '';
                    textEl.innerHTML = 'Calculating…';

                    const res = await this.api('preview_property_arrears', { lot_area: lotArea, buyers_acceptance_date: bad }, 'POST');

                    spinnerEl.style.display = 'none';
                    if (res?.status === 'success' && res.data) {
                        const d = res.data;
                        if (d.month_count === 0) {
                            // The server says why (it knows the HOA's billing-month rule).
                            textEl.innerHTML = '<i class="bi bi-info-circle me-1"></i>No arrears will be generated yet.' + (d.message ? ' ' + this.sanitizeHTML(d.message) : '');
                            previewEl.className = 'alert alert-secondary py-2 px-3 small';
                        } else {
                            const proRateNote = d.first_month_amount && d.first_month_amount !== d.monthly_amount
                                ? ` <span class="text-muted">(first month pro-rated: ₱${parseFloat(d.first_month_amount).toLocaleString('en-PH', {minimumFractionDigits:2})})</span>`
                                : '';
                            const span = d.range_label ? ` (${this.sanitizeHTML(d.range_label)})` : '';
                            textEl.innerHTML = `<i class="bi bi-calculator me-1"></i>Will generate <strong>${d.month_count} month${d.month_count > 1 ? 's' : ''}</strong> of arrears${span} &mdash; `
                                + `₱${parseFloat(d.monthly_amount).toLocaleString('en-PH', {minimumFractionDigits:2})}/mo${proRateNote}, `
                                + `total <strong>₱${parseFloat(d.total_amount).toLocaleString('en-PH', {minimumFractionDigits:2})}</strong>`;
                            previewEl.className = 'alert alert-info py-2 px-3 small';
                        }
                    } else {
                        previewEl.style.display = 'none';
                    }
                };

                document.getElementById('ap-acceptance-date').addEventListener('change', () => {
                    clearTimeout(_previewTimer);
                    _previewTimer = setTimeout(_triggerPreview, 300);
                });
                document.getElementById('ap-lot-area').addEventListener('change', () => {
                    // @ts-ignore
                    if (document.getElementById('ap-acceptance-date').value) {
                        clearTimeout(_previewTimer);
                        _previewTimer = setTimeout(_triggerPreview, 300);
                    }
                });

                // ── Quick Add Owner modal ────────────────────────────────────
                document.getElementById('ap-quick-add-owner-btn').addEventListener('click', () => {
                    // @ts-ignore
                    ['qo-first-name','qo-last-name','qo-email','qo-phone'].forEach(id => { document.getElementById(id).value = ''; });
                    document.getElementById('qo-error').style.display = 'none';
                    ownerModal.show();
                });

                const _closeOwnerModal = () => {
                    ownerModal.hide();
                    // Re-ensure main modal backdrop is intact
                    if (!document.querySelector('.modal-backdrop')) {
                        document.body.insertAdjacentHTML('beforeend', '<div class="modal-backdrop fade show"></div>');
                    }
                };
                document.getElementById('ap-quick-owner-close').addEventListener('click', _closeOwnerModal);
                document.getElementById('ap-quick-owner-cancel').addEventListener('click', _closeOwnerModal);

                document.getElementById('qo-save-btn').addEventListener('click', async () => {
                    // @ts-ignore
                    const firstName = document.getElementById('qo-first-name').value.trim();
                    // @ts-ignore
                    const lastName  = document.getElementById('qo-last-name').value.trim();
                    const errEl     = document.getElementById('qo-error');
                    if (!firstName || !lastName) {
                        errEl.textContent = 'First name and last name are required.';
                        errEl.style.display = '';
                        return;
                    }
                    const btn = document.getElementById('qo-save-btn');
                    btn.querySelector('.btn-label').classList.add('d-none');
                    btn.querySelector('.spinner-border').classList.remove('d-none');
                    // @ts-ignore
                    btn.disabled = true;

                    const res = await this.api('save_owner', {
                        first_name: firstName,
                        last_name:  lastName,
                        // @ts-ignore
                        email:      document.getElementById('qo-email').value.trim(),
                        // @ts-ignore
                        phone:      document.getElementById('qo-phone').value.trim(),
                    }, 'POST');

                    btn.querySelector('.btn-label').classList.remove('d-none');
                    btn.querySelector('.spinner-border').classList.add('d-none');
                    // @ts-ignore
                    btn.disabled = false;

                    if (res?.status === 'success' && res.id) {
                        // Add the new owner to the dropdown and select them
                        const select = document.getElementById('ap-owner-id');
                        const opt = document.createElement('option');
                        opt.value = res.id;
                        opt.textContent = `${lastName.toUpperCase()}, ${firstName}`;
                        opt.selected = true;
                        select.appendChild(opt);
                        _closeOwnerModal();
                        this.showNotification(`Owner "${firstName} ${lastName}" created and selected.`, 'success');
                    } else {
                        errEl.textContent = res?.message || 'Failed to create owner.';
                        errEl.style.display = '';
                    }
                });

                // ── Save helpers ─────────────────────────────────────────────
                const _collectPayload = () => ({
                    // @ts-ignore
                    block:                   parseInt(document.getElementById('ap-block').value || '0'),
                    // @ts-ignore
                    lot:                     parseInt(document.getElementById('ap-lot').value || '0'),
                    // @ts-ignore
                    lot_area:                parseFloat(document.getElementById('ap-lot-area').value || '0'),
                    // @ts-ignore
                    model:                   document.getElementById('ap-model').value.trim(),
                    // @ts-ignore
                    status:                  document.getElementById('ap-status').value,
                    // @ts-ignore
                    owner_id:                document.getElementById('ap-owner-id').value || null,
                    // @ts-ignore
                    buyers_acceptance_date:  document.getElementById('ap-acceptance-date').value || null,
                    // @ts-ignore
                    move_in_date:            document.getElementById('ap-move-in-date').value || null,
                    // @ts-ignore
                    is_pasalo:               document.getElementById('ap-is-pasalo').checked ? '1' : '0',
                    // @ts-ignore
                    assumed_by_name:         document.getElementById('ap-assumed-by').value.trim(),
                    // @ts-ignore
                    acquired_by_developer:   document.getElementById('ap-dev-acq').checked ? '1' : '0',
                });

                const _validate = () => {
                    let ok = true;
                    // @ts-ignore
                    const block = parseInt(document.getElementById('ap-block').value);
                    // @ts-ignore
                    const lot   = parseInt(document.getElementById('ap-lot').value);
                    const blockInput = document.getElementById('ap-block');
                    const lotInput   = document.getElementById('ap-lot');
                    if (!block || block < 1) {
                        blockInput.classList.add('is-invalid');
                        document.getElementById('ap-block-err').textContent = 'Required.';
                        ok = false;
                    } else { blockInput.classList.remove('is-invalid'); }
                    if (!lot || lot < 1) {
                        lotInput.classList.add('is-invalid');
                        document.getElementById('ap-lot-err').textContent = 'Required.';
                        ok = false;
                    } else { lotInput.classList.remove('is-invalid'); document.getElementById('ap-lot-err').textContent = ''; }
                    // Check block+lot duplicate directly
                    if (ok && _existingBlockLots.has(`${block}_${lot}`)) {
                        lotInput.classList.add('is-invalid');
                        document.getElementById('ap-lot-err').textContent = `Block ${block} Lot ${lot} already exists.`;
                        ok = false;
                    }
                    return ok;
                };

                const _setLoading = (btn, loading) => {
                    btn.querySelector('.btn-label').classList.toggle('d-none', loading);
                    btn.querySelector('.spinner-border').classList.toggle('d-none', !loading);
                    btn.disabled = loading;
                };

                const _doSave = async (addAnother) => {
                    if (!_validate()) return;
                    const errorEl = document.getElementById('ap-save-error');
                    errorEl.textContent = '';
                    const saveBtn  = document.getElementById('ap-save-btn');
                    const otherBtn = document.getElementById('ap-save-add-another-btn');
                    _setLoading(addAnother ? otherBtn : saveBtn, true);
                    // @ts-ignore
                    (addAnother ? saveBtn : otherBtn).disabled = true;

                    this._lastApiError = null;
                    const res = await this.api('add_property', _collectPayload(), 'POST');

                    _setLoading(addAnother ? otherBtn : saveBtn, false);
                    // @ts-ignore
                    (addAnother ? saveBtn : otherBtn).disabled = false;

                    if (res?.status === 'success') {
                        this.showNotification(res.message, 'success');
                        if (addAnother) {
                            // Reset form fields but keep the modal open
                            ['ap-block','ap-lot','ap-lot-area','ap-model','ap-acceptance-date','ap-move-in-date','ap-assumed-by'].forEach(id => {
                                // @ts-ignore
                                const el = document.getElementById(id); if (el) el.value = '';
                            });
                            // @ts-ignore
                            document.getElementById('ap-is-pasalo').checked = false;
                            // @ts-ignore
                            document.getElementById('ap-dev-acq').checked = false;
                            document.getElementById('ap-assumed-row').style.display = 'none';
                            document.getElementById('ap-arrears-preview').style.display = 'none';
                            // @ts-ignore
                            document.getElementById('ap-owner-id').value = '';
                            document.getElementById('ap-block').classList.remove('is-invalid');
                            document.getElementById('ap-lot').classList.remove('is-invalid');
                            document.getElementById('ap-block').focus();
                            // Refresh properties list in background
                            this.propertiesState.allData = null;
                        } else {
                            mainModal.hide();
                            // Navigate to new property detail page
                            if (res.property_id) {
                                this.propertiesState.allData = null;
                                // @ts-ignore
                                setTimeout(() => this.router(`properties/${res.property_id}`), 350);
                            } else {
                                this.propertiesState.allData = null;
                                this.router();
                            }
                        }
                    } else {
                        errorEl.textContent = res?.message || this._lastApiError || 'Failed to create property.';
                    }
                };

                document.getElementById('ap-save-btn').addEventListener('click', () => _doSave(false));
                document.getElementById('ap-save-add-another-btn').addEventListener('click', () => _doSave(true));
            };

App.smartSortProperties = function (data, groupBy, secondarySort, secondaryDir) {
                // Primary sort by group
                const grouped = data.reduce((acc, item) => {
                    let groupKey;
                    switch(groupBy) {
                        case 'standing':
                            groupKey = item.standing_clean || item.standing || 'N/A';
                            break;
                        case 'status':
                            groupKey = item.status || 'Unknown';
                            break;
                        case 'block':
                            groupKey = `Block ${item.block}`;
                            break;
                        default: // 'none'
                            groupKey = 'All';
                    }
                    if (!acc[groupKey]) acc[groupKey] = [];
                    acc[groupKey].push(item);
                    return acc;
                }, {});

                // Sort each group by secondary sort
                const sortOrder = (a, b, key) => {
                    let valA = a[key];
                    let valB = b[key];

                    // Handle special cases
                    if (key === 'block_lot') {
                        const blockA = parseInt(a.block, 10);
                        const lotA = parseInt(a.lot, 10);
                        const blockB = parseInt(b.block, 10);
                        const lotB = parseInt(b.lot, 10);
                        if (blockA !== blockB) return secondaryDir === 'asc' ? blockA - blockB : blockB - blockA;
                        return secondaryDir === 'asc' ? lotA - lotB : lotB - lotA;
                    }

                    if (key === 'total_arrears' || key === 'advance_payment') {
                        valA = parseFloat(valA) || 0;
                        valB = parseFloat(valB) || 0;
                        return secondaryDir === 'asc' ? valA - valB : valB - valA;
                    }

                    if (key === 'unpaid_arrear_months') {
                        valA = parseInt(valA) || 0;
                        valB = parseInt(valB) || 0;
                        return secondaryDir === 'asc' ? valA - valB : valB - valA;
                    }

                    // String comparison
                    valA = String(valA || '').toLowerCase();
                    valB = String(valB || '').toLowerCase();
                    if (secondaryDir === 'asc') return valA.localeCompare(valB);
                    return valB.localeCompare(valA);
                };

                // Sort within each group
                Object.keys(grouped).forEach(groupKey => {
                    grouped[groupKey].sort((a, b) => sortOrder(a, b, secondarySort));
                });

                // Order groups intelligently
                const groupOrder = {
                    standing: ['Delinquent', 'Good Standing', 'N/A'],
                    status: this.getLookupOptions('property_status').map(o => o.lookup_key),
                    block: 'numeric',
                    none: ['All']
                };

                const sortedKeys = Object.keys(grouped).sort((a, b) => {
                    const order = groupOrder[groupBy];
                    if (order === 'numeric') {
                        const numA = parseInt(a.match(/\d+/)?.[0]) || 0;
                        const numB = parseInt(b.match(/\d+/)?.[0]) || 0;
                        return numA - numB;
                    }
                    const indexA = order.indexOf(a);
                    const indexB = order.indexOf(b);
                    if (indexA === -1) return 1;
                    if (indexB === -1) return -1;
                    return indexA - indexB;
                });

                // Flatten sorted result
                return sortedKeys.reduce((acc, groupKey) => {
                    // Add group header marker if not 'none'
                    if (groupBy !== 'none') {
                        acc.push({ ...grouped[groupKey][0], _isGroupHeader: true, _groupName: groupKey });
                    }
                    acc.push(...grouped[groupKey]);
                    return acc;
                }, []);
            };

App.renderPropertyArrearsPage = async function (container, propertyId) {
    if (!['admin', 'superadmin'].includes(this.user.role)) return this.renderAccessDenied(container);

    const details = await this.api('get_property_details', { id: propertyId }, 'GET');
    if (!details) return;

    const { property, arrears, total_arrears } = details.data;

    const currentOutstandingBalanceHtml = `<p class="alert alert-info fw-bold">Current Outstanding Balance: ${this.formatCurrency(total_arrears)}</p>`;

    const arrearsRows = arrears.map(ar => {
        let actionButtons = '';
        // Show buttons for both 'paid' and 'unpaid' statuses
        if (ar.status === 'paid' || ar.status === 'unpaid') {
            const isUnpaid = ar.status === 'unpaid';
            const toggleButtonClass = isUnpaid ? 'btn-success' : 'btn-warning';
            const toggleButtonText = isUnpaid ? 'Paid' : 'Unpaid';
            const toggleButtonIcon = isUnpaid ? 'bi-check-circle-fill' : 'bi-x-circle-fill';
            
            actionButtons = `
                <div class="btn-group" role="group">
                    <button class="btn btn-sm ${toggleButtonClass} toggle-paid-status-btn" data-id="${ar.id}" data-current-status="${ar.status}" title="Mark as ${toggleButtonText}">
                        <i class="bi ${toggleButtonIcon}"></i> ${toggleButtonText}
                    </button>
                    <button class="btn btn-sm btn-primary edit-arrear-btn" data-id="${ar.id}" data-month="${ar.month}" data-year="${ar.year}" data-amount="${ar.amount}" title="Edit">
                        <i class="bi bi-pencil-fill"></i> Edit
                    </button>
                    <button class="btn btn-sm btn-danger delete-arrear-btn" data-id="${ar.id}" title="Delete">
                        <i class="bi bi-trash-fill"></i> Delete
                    </button>
                </div>`;
        } else {
            // For other statuses like 'voided'
            actionButtons = `<span class="text-muted">${this.formatStatus(ar.status)}</span>`;
        }

        return `
            <tr class="${ar.status === 'voided' ? 'table-secondary text-muted' : ''} ${ar.status === 'paid' ? 'table-success' : ''}">
                <td>${ar.month_name} ${ar.year}</td>
                <td class="text-end">${this.formatCurrency(ar.amount)}</td>
                <td><span class="badge bg-${{'paid':'success', 'unpaid':'danger', 'voided':'dark'}[ar.status] || 'secondary'}">${this.formatStatus(ar.status)}</span></td>
                <td>${actionButtons}</td>
            </tr>`;
    }).join('') || '<tr><td colspan="4" class="text-center">No arrears found for this property.</td></tr>';

    container.innerHTML = `
        <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
            <div>
                <h1 class="h3 mb-0">Manage Arrears</h1>
                <p class="text-muted fs-6 mb-0">For: Block ${property.block} Lot ${property.lot}</p>
            </div>
            <a href="#/property/${propertyId}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Details</a>
        </div>
        ${currentOutstandingBalanceHtml}
        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header">Add / Edit Arrear</div>
                    <div class="card-body">
                        <form id="arrear-form">
                            <input type="hidden" name="id" value="">
                            <input type="hidden" name="property_id" value="${propertyId}">
                            <div class="mb-3">
                                <label class="form-label">Month</label>
                                <select name="month" class="form-select" required>${Array.from({length:12}, (_,i) => `<option value="${i+1}">${new Date(0,i).toLocaleString('en-US',{month:'long'})}</option>`).join('')}</select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Year</label>
                                <input type="number" name="year" class="form-control" value="${new Date().getFullYear()}" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Amount</label>
                                <input type="text" name="amount" class="form-control format-number" required>
                            </div>
                            <button type="submit" class="btn btn-primary">Save Arrear</button>
                            <button type="button" id="clear-arrear-form" class="btn btn-secondary">Clear</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">Existing Arrears</div>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead><tr><th scope="col">Period</th><th scope="col" class="text-end">Amount</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
                            <tbody>${arrearsRows}</tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>`;

    // Event listeners for the page
    const form = document.getElementById('arrear-form');
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        // @ts-ignore
        const payload = Object.fromEntries(new FormData(form));
        // @ts-ignore
        if (payload.amount) payload.amount = payload.amount.replace(/,/g, '');
        const result = await this.api('save_arrear', payload, 'POST');
        if (result) {
            App.notify.success(result.message);
            this.router(); // Refresh the page content
        }
    });

    document.getElementById('clear-arrear-form').addEventListener('click', () => {
        // @ts-ignore
        form.reset();
        // @ts-ignore
        form.elements['id'].value = '';
    });

    container.querySelectorAll('.edit-arrear-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            // @ts-ignore
            form.elements['id'].value = btn.dataset.id;
            // @ts-ignore
            form.elements['month'].value = btn.dataset.month;
            // @ts-ignore
            form.elements['year'].value = btn.dataset.year;
            // @ts-ignore
            form.elements['amount'].value = btn.dataset.amount;
            form.scrollIntoView({ behavior: 'smooth' });
        });
    });

    container.querySelectorAll('.toggle-paid-status-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const currentStatus = btn.dataset.currentStatus;
            const action = currentStatus === 'unpaid' ? 'mark_arrear_paid' : 'mark_arrear_unpaid';
            const newStatus = currentStatus === 'unpaid' ? 'paid' : 'unpaid';

            if (await App.notify.confirm(`Are you sure you want to change the status of this arrear to "${newStatus}"?`)) {
                const result = await this.api(action, { id: btn.dataset.id }, 'POST');
                if (result) {
                    App.notify.success(result.message);
                    this.router(); // Refresh
                }
            }
        });
    });

    container.querySelectorAll('.delete-arrear-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (await App.notify.confirm('Are you sure you want to permanently delete this arrear? This action cannot be undone.')) {
                const result = await this.api('delete_arrear', { id: btn.dataset.id }, 'POST');
                if (result) {
                    App.notify.success(result.message);
                    this.router(); // Refresh
                }
            }
        });
    });
};

App.handleBulkSendSOAByMonth = async function () {
                const resultDiv = document.getElementById('bulk-soa-month-result');
                const btn = document.getElementById('bulk-send-soa-month-btn');
                // @ts-ignore
                const monthName = document.getElementById('bulk-soa-month')?.options[document.getElementById('bulk-soa-month')?.selectedIndex]?.text;
                
                // @ts-ignore
                if (!month || !year) { App.notify.warning('Please select a month and year.'); return; }
                // @ts-ignore
                if (!await App.notify.confirm(`Queue SOA emails for all homeowners with unpaid arrears for ${monthName} ${year}?\n\nEmails will be sent in the background \u2014 you can continue using the app.`)) return;
                
                // @ts-ignore
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Fetching recipients...';
                if (resultDiv) { resultDiv.style.display = 'none'; }
                
                try {
                    // @ts-ignore
                    const recipientsResponse = await this.api('get_recipients_for_bulk_soa_by_month', { month, year }, 'GET', false);
                    if (!recipientsResponse || !recipientsResponse.data || recipientsResponse.data.length === 0) {
                        if (resultDiv) {
                            resultDiv.className = 'alert alert-warning';
                            // @ts-ignore
                            resultDiv.textContent = `No homeowners with unpaid arrears and valid email for ${monthName} ${year}.`;
                            resultDiv.style.display = 'block';
                        }
                        return;
                    }
                    
                    const recipients = recipientsResponse.data;
                    const items = recipients.map(r => ({
                        type: 'soa',
                        property_id: r.id,
                        block: r.block,
                        lot: r.lot,
                        email: r.email,
                        payload: {}
                    }));
                    // @ts-ignore
                    this.enqueueEmails(items, `SOA \u2014 ${monthName} ${year}`);

                    if (resultDiv) {
                        resultDiv.className = 'alert alert-success';
                        resultDiv.innerHTML = `<i class="bi bi-check-circle me-1"></i><strong>${items.length} emails queued.</strong> Sending in background \u2014 watch the widget at the bottom-right corner.`;
                        resultDiv.style.display = 'block';
                    }
                } catch (error) {
                    if (resultDiv) {
                        resultDiv.className = 'alert alert-danger';
                        resultDiv.textContent = 'Error: ' + error.message;
                        resultDiv.style.display = 'block';
                    }
                } finally {
                    // @ts-ignore
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-envelope-paper"></i> Send SOAs for Month';
                }
            };

App.showBulkSOAMessageModal = function () {
                const modalId = 'bulk-soa-message-modal';
                if (!document.getElementById(modalId)) {
                    document.getElementById('modal-container').innerHTML += `
                        <div class="modal fade" id="${modalId}" tabindex="-1">
                            <div class="modal-dialog modal-lg">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">Bulk Send SOAs</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body">
                                        <p>You can add an optional message to the body of the email. The Statement of Account will be attached automatically.</p>
                                        <div class="form-group mb-3">
                                            <label for="bulk-soa-message" class="form-label">Custom Message (Optional)</label>
                                            <textarea id="bulk-soa-message" class="form-control" rows="4"></textarea>
                                        </div>
                                        <div class="border rounded p-3 bg-warning bg-opacity-10">
                                            <div class="form-check form-switch mb-2">
                                                <input class="form-check-input" type="checkbox" id="bulk-soa-test-mode" role="switch">
                                                <label class="form-check-label fw-bold text-warning-emphasis" for="bulk-soa-test-mode">
                                                    ?? Test Mode \u2014 redirect all emails to a test address
                                                </label>
                                            </div>
                                            <div id="bulk-soa-test-email-row" style="display:none">
                                                <input type="email" class="form-control form-control-sm mb-1" id="bulk-soa-test-email" placeholder="testadmin@example.com">
                                                <small class="text-muted">All SOA emails will go to <strong>this address only</strong> \u2014 homeowners won't receive anything. Use this to preview the email before the real send.</small>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="button" class="btn btn-primary" id="confirm-bulk-soa-send">Proceed to Send</button>
                                    </div>
                                </div>
                            </div>
                        </div>`;
                }
                const modalElement = document.getElementById(modalId);
                const modalInstance = bootstrap.Modal.getOrCreateInstance(modalElement);
                
                modalElement.addEventListener('shown.bs.modal', () => {
                    // @ts-ignore
                    tinymce.remove('#bulk-soa-message'); // clear any stale instance first
                    // @ts-ignore
                    tinymce.init({
                        selector: '#bulk-soa-message',
                        base_url: 'https://cdn.jsdelivr.net/npm/tinymce@5.10.9',
                        suffix: '.min',
                        height: 250,
                        menubar: false,
                        plugins: 'lists link wordcount',
                        toolbar: 'undo redo | bold italic | bullist numlist'
                    });
                    // Wire test-mode toggle visibility
                    const testToggle = document.getElementById('bulk-soa-test-mode');
                    const testRow = document.getElementById('bulk-soa-test-email-row');
                    if (testToggle && testRow) {
                        // @ts-ignore
                        testToggle.checked = false;
                        testRow.style.display = 'none';
                        // @ts-ignore
                        testToggle.onchange = () => { testRow.style.display = testToggle.checked ? 'block' : 'none'; };
                    }
                }, { once: true });

                modalElement.addEventListener('hidden.bs.modal', () => {
                    // @ts-ignore
                    tinymce.remove('#bulk-soa-message');
                }, { once: true });

                modalInstance.show();
            };

