// Extracted from app.js on 2026-09-14. Do not re-merge.
/**
 * Payments / POS: new payment modal, summary, receipts, payments list,
 * edit/save, export, reconciliation, POS property select & forms.
 */

App.showNewPaymentModal = async function () {
                const result = await this.api('get_pos_data', {}, 'GET');
                if (!result || !result.properties) return;

                // @ts-ignore
                const propertyOptions = this.buildPropertyOptions(result.properties, { showDev: true });

                const modalBody = `
                    <div class="row g-3">
                        <div class="col-lg-5">
                            <div class="card border-0 shadow-sm" id="step1-card">
                                <div class="card-header py-2 d-flex justify-content-between align-items-center" id="step1-header" style="cursor:pointer;background:var(--bg-subtle)">
                                    <h6 class="mb-0"><i class="bi bi-house-door me-2"></i>Step 1: Select Property</h6>
                                    <i class="bi bi-chevron-up small" id="step1-chevron"></i>
                                </div>
                                <div class="card-body p-2" id="step1-body">
                                    <input type="text" id="property-search-input" class="form-control form-control-sm mb-2" placeholder="Search: &quot;13 7&quot; or &quot;13&quot; or owner name...">
                                    <select class="form-select form-select-sm" id="property_id_select" name="property_id" required size="6" style="font-size:0.8rem">
                                        <option value="">-- Select a property --</option>
                                        ${propertyOptions}
                                    </select>
                                </div>
                                <div class="card-body py-2 px-3" id="step1-summary" style="display:none">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="fw-semibold small" id="step1-summary-text"></span>
                                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="step1-change-btn" style="font-size:0.7rem"><i class="bi bi-arrow-repeat me-1"></i>Change</button>
                                    </div>
                                </div>
                            </div>
                            <div id="transaction-selection" class="mt-2" style="display: none;"></div>
                            <form id="pos-form" class="mt-2" style="display: none;"></form>
                        </div>
                        <div class="col-lg-7">
                            <div id="cashier-info-panel" style="display: none;"></div>
                        </div>
                    </div>`;

                // Remove any existing new-payment-modal
                document.getElementById('new-payment-modal')?.remove();
                document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());

                const wrapper = document.createElement('div');
                wrapper.innerHTML = `
                    <div class="modal fade" id="new-payment-modal" tabindex="-1">
                        <div class="modal-dialog modal-xl modal-dialog-centered">
                            <div class="modal-content" style="min-height:600px">
                                <div class="modal-header" style="background:linear-gradient(135deg,#1e3a8a 0%,#2563eb 100%)">
                                    <h5 class="modal-title text-white fw-bold"><i class="bi bi-credit-card me-2"></i>New Payment</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body" style="overflow-y:auto">${modalBody}</div>
                            </div>
                        </div>
                    </div>`;
                document.body.appendChild(wrapper.firstElementChild);

                const modalEl = document.getElementById('new-payment-modal');
                const modal = new bootstrap.Modal(modalEl);

                modalEl.addEventListener('hidden.bs.modal', () => {
                    modalEl.remove();
                    if (document.querySelector('.modal.show')) return;
                    document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
                    document.body.classList.remove('modal-open');
                    document.body.style.overflow = '';
                    document.body.style.paddingRight = '';
                }, { once: true });

                modal.show();

                // Attach handlers after modal is shown
                modalEl.addEventListener('shown.bs.modal', () => {
                    const searchInput = document.getElementById('property-search-input');
                    const selectElement = document.getElementById('property_id_select');
                    // @ts-ignore
                    const originalOptions = Array.from(selectElement.options);

                    if (searchInput) searchInput.focus();

                    searchInput.addEventListener('input', () => {
                        // @ts-ignore
                        let searchText = searchInput.value.toLowerCase().trim();
                        const numberPattern = /^(\d+)\s+(?:lot\s+)?(\d+)$/i;
                        const blockNumberPattern = /^block\s+(\d+)\s+(?:lot\s+)?(\d+)$/i;
                        let smartSearch = searchText;
                        if (numberPattern.test(searchText)) { const m = searchText.match(numberPattern); smartSearch = `block ${m[1]} lot ${m[2]}`; }
                        else if (blockNumberPattern.test(searchText)) { const m = searchText.match(blockNumberPattern); smartSearch = `block ${m[1]} lot ${m[2]}`; }

                        selectElement.innerHTML = '';
                        let matchCount = 0;
                        originalOptions.forEach(option => {
                            // @ts-ignore
                            if (option.value === "") { selectElement.add(option.cloneNode(true)); }
                            // @ts-ignore
                            else if (option.text.toLowerCase().includes(smartSearch) || option.text.toLowerCase().includes(searchText)) { selectElement.add(option.cloneNode(true)); matchCount++; }
                        });
                        // @ts-ignore
                        if (matchCount === 1 && selectElement.options.length === 2) {
                            // @ts-ignore
                            selectElement.selectedIndex = 1;
                            this.handlePosPropertySelect({ target: selectElement });
                        }
                    });

                    // @ts-ignore
                    selectElement.addEventListener('change', (e) => { if (e.target.value) this.handlePosPropertySelect(e); });

                    // Step 1 collapse/expand
                    const step1Header = document.getElementById('step1-header');
                    const step1Body = document.getElementById('step1-body');
                    const step1Summary = document.getElementById('step1-summary');
                    const step1Chevron = document.getElementById('step1-chevron');
                    const step1ChangeBtn = document.getElementById('step1-change-btn');

                    step1Header.addEventListener('click', () => {
                        const isCollapsed = step1Body.style.display === 'none';
                        step1Body.style.display = isCollapsed ? '' : 'none';
                        // @ts-ignore
                        step1Summary.style.display = isCollapsed ? 'none' : (selectElement.value ? '' : 'none');
                        step1Chevron.className = isCollapsed ? 'bi bi-chevron-up small' : 'bi bi-chevron-down small';
                    });

                    step1ChangeBtn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        step1Body.style.display = '';
                        step1Summary.style.display = 'none';
                        step1Chevron.className = 'bi bi-chevron-up small';
                        searchInput.focus();
                        document.getElementById('cashier-info-panel').style.display = 'none';
                        document.getElementById('transaction-selection').style.display = 'none';
                        document.getElementById('pos-form').style.display = 'none';
                    });
                }, { once: true });
            };

App.initiatePayment = async function (e) {
                e.preventDefault();
                const form = e.target;
                // @ts-ignore
                const propertyId = document.getElementById('property_id_select').value;
                const paymentAmount = form.querySelector('input[name="payment_amount"]').value.replace(/,/g, '');

                if (!propertyId || !paymentAmount || parseFloat(paymentAmount) <= 0) {
                    return this.showErrorModal('Please select a property and enter a valid payment amount.');
                }
                
                const payload = {
                    property_id: propertyId,
                    payment_amount: paymentAmount,
                    payment_date: form.querySelector('#pos-payment-date')?.value || new Date().toISOString().split('T')[0],
                    pay_dues: (() => { const el = form.querySelector('#pay-dues-checkbox'); return el ? (el.type === 'hidden' ? el.value === '1' : el.checked) : false; })(),
                    pay_membership: form.querySelector('#pay-membership-checkbox')?.checked || false,
                    bond_type: form.querySelector('input[name="bond_type"]:checked')?.value || null,
                    advance_months_to_pay: parseInt(form.querySelector('#advance-months')?.value, 10) || 0,
                    car_sticker_type: form.querySelector('input[name="car_sticker_type"]:checked')?.value || null,
                    service_product_id: form.querySelector('#pos-service-product-id')?.value || null
                };
                
                this.showPaymentSummaryModal(payload);
            };

App.showPaymentSummaryModal = async function (payload) {
				const propertySelect = document.getElementById('property_id_select');
				// @ts-ignore
				const propertyName = propertySelect.options[propertySelect.selectedIndex].text;

				// Determine which receipt types are needed
				const needsOR = payload.pay_dues || payload.pay_membership || !!payload.car_sticker_type || !!payload.service_product_id;
				const needsAR = !!payload.bond_type;

				let breakdownHtml = '';
				const allocationNotes = [];
				let remainingTender = Math.max(0, parseFloat(payload.payment_amount) || 0);
				const money = (n) => Math.round((Number(n) || 0) * 100) / 100;
				const takeFullOrSkip = (cost, label) => {
					const full = money(cost);
					if (full <= 0) return;
					if (remainingTender + 0.009 >= full) {
						remainingTender = money(remainingTender - full);
						return full;
					}
					allocationNotes.push(`${label} (${this.formatCurrency(full)}) is not included. This amount does not cover it.`);
					return 0;
				};
				if (payload.bond_type) {
					const bondRadio = document.querySelector(`input[name="bond_type"][value="${payload.bond_type}"]`);
					if (bondRadio) {
						const bondLabelEl = bondRadio.closest('label') || bondRadio.closest('.form-check');
						const bondLabel = (bondLabelEl ? (bondLabelEl.querySelector('strong')?.textContent || bondLabelEl.textContent) : payload.bond_type).trim();
						const applied = takeFullOrSkip(bondRadio.dataset.cost, bondLabel);
						if (applied > 0) {
							breakdownHtml += `<tr><td><span class="badge bg-info me-1" style="font-size:0.65rem">AR</span>${this.sanitizeHTML(bondLabel)}</td><td class="text-end">${this.formatCurrency(applied)}</td></tr>`;
						}
					}
				}
				if (payload.car_sticker_type) {
					const stickerRadio = document.querySelector(`input[name="car_sticker_type"][value="${payload.car_sticker_type}"]`);
					if (stickerRadio) {
						const stickerLabelEl = stickerRadio.closest('label')?.querySelector('strong');
						const stickerLabel = stickerLabelEl ? stickerLabelEl.textContent + ' Sticker' : (payload.car_sticker_type === '4wheel' ? '4-Wheel Vehicle Sticker' : '2/3-Wheel Vehicle Sticker');
						const applied = takeFullOrSkip(stickerRadio.dataset.cost, stickerLabel);
						if (applied > 0) {
							breakdownHtml += `<tr><td><span class="badge bg-success me-1" style="font-size:0.65rem">OR</span>${this.sanitizeHTML(stickerLabel)}</td><td class="text-end">${this.formatCurrency(applied)}</td></tr>`;
						}
					}
				}
				let membershipFull = 0;
				let tenderAtMembership = 0;
				const notesBeforeMembership = allocationNotes.length;
				if (payload.pay_membership) {
					const membershipCheckbox = document.getElementById('pay-membership-checkbox');
					if (membershipCheckbox) {
						membershipFull = money(membershipCheckbox.dataset.cost);
						tenderAtMembership = remainingTender;
					}
				}
				// Membership fee and association dues share what is left after bond/sticker. When the amount cannot cover both,
				// the officer picks which one is settled first (membership first unless they change it).
				const duesOwed = money(Array.from(document.querySelectorAll('.soa-item')).reduce((sum, el) => sum + (parseFloat(el.dataset.amount) || 0), 0));
				const canChooseSplit = !!(payload.pay_membership && payload.pay_dues && !payload.service_product_id
					&& membershipFull > 0 && duesOwed > 0 && tenderAtMembership > 0
					&& tenderAtMembership + 0.009 < membershipFull + duesOwed);
				let splitChoice = 'membership_first';
				const splitFor = (choice) => {
					const toMembership = choice === 'dues_first'
						? Math.min(Math.max(money(tenderAtMembership - duesOwed), 0), membershipFull)
						: Math.min(tenderAtMembership, membershipFull);
					const membership = money(toMembership);
					return { membership, afterMembership: money(tenderAtMembership - membership) };
				};
				const membershipNote = (choice, applied) => {
					if (membershipFull - applied <= 0.009) return '';
					if (choice === 'dues_first') {
						return applied > 0
							? `Association dues are settled first. This amount covers ${this.formatCurrency(applied)} of the ${this.formatCurrency(membershipFull)} membership fee; the rest stays due.`
							: `Association dues are settled first. The ${this.formatCurrency(membershipFull)} membership fee is not included and stays due.`;
					}
					return `This amount covers ${this.formatCurrency(applied)} of the ${this.formatCurrency(membershipFull)} membership fee. Increase the amount to pay membership in full before association dues are included.`;
				};
				const membershipRow = (applied) => `<td><span class="badge bg-success me-1" style="font-size:0.65rem">OR</span>Membership Fee</td><td class="text-end">${this.formatCurrency(applied)}</td>`;
				const duesRow = (amount) => `<td><span class="badge bg-success me-1" style="font-size:0.65rem">OR</span>Association Dues</td><td class="text-end">${this.formatCurrency(amount)}</td>`;
				const firstSplit = splitFor(splitChoice);
				if (payload.pay_membership && membershipFull > 0) {
					remainingTender = firstSplit.afterMembership;
					breakdownHtml += `<tr id="split-row-membership"${firstSplit.membership > 0 ? '' : ' style="display:none"'}>${membershipRow(firstSplit.membership)}</tr>`;
					const mNote = membershipNote(splitChoice, firstSplit.membership);
					if (mNote) allocationNotes.push(mNote);
				}
				if (payload.service_product_id) {
					const svcBtn = document.querySelector(`.pos-service-btn[data-product-id="${payload.service_product_id}"]`);
					if (svcBtn) {
						const applied = takeFullOrSkip(svcBtn.dataset.productPrice, svcBtn.dataset.productName || 'Service');
						if (applied > 0) {
							breakdownHtml += `<tr><td><span class="badge bg-success me-1" style="font-size:0.65rem">OR</span>${this.sanitizeHTML(svcBtn.dataset.productName)}</td><td class="text-end">${this.formatCurrency(applied)}</td></tr>`;
						}
					}
				}
				if (payload.pay_dues && (remainingTender > 0 || canChooseSplit)) {
					breakdownHtml += `<tr id="split-row-dues"${remainingTender > 0 ? '' : ' style="display:none"'}>${duesRow(remainingTender)}</tr>`;
					remainingTender = 0;
				}
				const allocationNote = allocationNotes.join(' ');

				// Receipt number inputs
				let receiptInputsHTML = '';
				if (needsOR) {
					receiptInputsHTML += `
						<div class="mb-3">
							<label for="modal_or_number" class="form-label fw-bold mb-1">
								<span class="badge bg-success me-1">OR</span>Official Receipt Number
							</label>
							<input type="text" id="modal_or_number" class="form-control form-control-lg fw-bold" value="${this._posNextOR || ''}" required placeholder="Enter OR number">
							<div class="form-text">Suggested next number: <strong>${this._posNextOR || '\u2014'}</strong> &nbsp;\u2014&nbsp; For dues &amp; membership payments</div>
						</div>`;
				}
				if (needsAR) {
					receiptInputsHTML += `
						<div class="mb-3">
							<label for="modal_ar_number" class="form-label fw-bold mb-1">
								<span class="badge bg-secondary me-1">AR</span>Acknowledgement Receipt Number
							</label>
							<input type="text" id="modal_ar_number" class="form-control form-control-lg fw-bold" value="${this._posNextAR || ''}" required placeholder="Enter AR number">
							<div class="form-text">Suggested next number: <strong>${this._posNextAR || '\u2014'}</strong> &nbsp;\u2014&nbsp; For construction bond payments</div>
						</div>`;
				}

				const modalHTML = `
				<div class="modal fade" id="payment-summary-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.25)">

							<!-- Header -->
							<div class="modal-header py-3" style="background:linear-gradient(135deg,#1e3a8a 0%,#2563eb 100%)">
								<h5 class="modal-title mb-0 text-white fw-bold">
									<i class="bi bi-receipt-cutoff me-2"></i>Review &amp; Confirm Payment
								</h5>
								<button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
							</div>

							<div class="modal-body p-0">

								<!-- Property + Date bar -->
								<div class="d-flex justify-content-between align-items-start px-4 py-3 border-bottom">
									<div>
										<div class="text-muted fw-bold" style="font-size:0.68rem;text-transform:uppercase;letter-spacing:.08em">Property</div>
										<div class="fw-bold" style="font-size:1rem">${propertyName}</div>
									</div>
									<div class="text-end">
										<div class="text-muted fw-bold" style="font-size:0.68rem;text-transform:uppercase;letter-spacing:.08em">Date</div>
										<div class="fw-bold" style="font-size:1rem">${payload.payment_date}</div>
									</div>
								</div>

								<!-- Breakdown table -->
								<div class="px-4 pt-3 pb-2">
									<table class="table table-sm mb-0">
										<thead class="table-light">
											<tr>
												<th scope="col" class="py-2" style="font-size:0.68rem;text-transform:uppercase;letter-spacing:.06em">Description</th>
												<th scope="col" class="py-2 text-end" style="font-size:0.68rem;text-transform:uppercase;letter-spacing:.06em">Amount</th>
											</tr>
										</thead>
										<tbody style="font-size:0.9rem">${breakdownHtml}</tbody>
									</table>
									${canChooseSplit ? `
									<div id="split-chooser" class="mt-2 p-2 rounded border" style="font-size:0.85rem">
										<div class="fw-bold mb-1">This amount does not cover both. Which should be settled first?</div>
										<div class="form-check">
											<input class="form-check-input" type="radio" name="pay-split-choice" id="split-choice-membership" value="membership_first" checked>
											<label class="form-check-label" for="split-choice-membership">Membership fee first <span class="text-muted">(default)</span></label>
										</div>
										<div class="form-check">
											<input class="form-check-input" type="radio" name="pay-split-choice" id="split-choice-dues" value="dues_first">
											<label class="form-check-label" for="split-choice-dues">Association dues first</label>
										</div>
									</div>` : ''}
									<div id="split-note" class="alert alert-warning py-2 px-3 mt-2 mb-0" style="font-size:0.85rem${allocationNote ? '' : ';display:none'}">${this.sanitizeHTML(allocationNote)}</div>
								</div>

								<!-- Total \u2014 large green display -->
								<div class="mx-4 mb-3 rounded-3 d-flex justify-content-between align-items-center px-4 py-3"
									style="background:linear-gradient(135deg,#14532d 0%,#16a34a 100%)">
									<span class="text-white fw-bold" style="font-size:0.78rem;text-transform:uppercase;letter-spacing:.1em">TOTAL AMOUNT</span>
									<span class="text-white fw-bold" style="font-size:1.75rem;line-height:1;letter-spacing:-.01em">${this.formatCurrency(payload.payment_amount)}</span>
								</div>

								<!-- Receipt inputs -->
								${receiptInputsHTML ? `
								<div class="px-4 pb-3" style="border-top:1px solid #e2e8f0;padding-top:12px!important">
									<div class="fw-bold mb-2" style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.07em;color:#1e40af">
										<i class="bi bi-receipt me-1"></i>Receipt Numbers
									</div>
									${receiptInputsHTML}
								</div>` : ''}

								<!-- Email checkbox -->
								<div class="px-4 pb-3">
									<div class="mb-3">
										<label for="modal_payment_method" class="form-label fw-bold mb-1" style="font-size:0.85rem">
											<i class="bi bi-wallet2 me-1"></i>Payment Method
										</label>
										<select id="modal_payment_method" class="form-select">
											${this.buildLookupOptionsHTML('payment_method', 'Cash')}
										</select>
									</div>
									<div class="mb-3" id="reference-number-group" style="display:none">
										<label for="modal_reference_number" class="form-label fw-bold mb-1" style="font-size:0.85rem">
											<i class="bi bi-hash me-1"></i>Reference Number
										</label>
										<input type="text" id="modal_reference_number" class="form-control" placeholder="Enter GCash/Bank reference number" required>
									</div>
									<div class="form-check">
										<input class="form-check-input" type="checkbox" id="send-payment-email-checkbox">
										<label class="form-check-label" for="send-payment-email-checkbox" style="font-size:0.85rem">
											<i class="bi bi-envelope me-1 text-muted"></i>Send email confirmation to owner
										</label>
									</div>
								</div>

							</div><!-- /modal-body -->

							<div class="modal-footer border-top py-3 gap-2">
								<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
									<i class="bi bi-x-circle me-1"></i>Cancel
								</button>
								<button type="button" class="btn btn-success btn-lg fw-bold flex-grow-1" id="confirm-payment-btn">
									<i class="bi bi-check-circle-fill me-2"></i>Confirm &amp; Process
								</button>
							</div>
						</div>
					</div>
				</div>`;

				// Ensure modal container exists
				let modalContainer = document.getElementById('modal-container');
				if (!modalContainer) {
					modalContainer = document.createElement('div');
					modalContainer.id = 'modal-container';
					document.body.appendChild(modalContainer);
				}
				modalContainer.innerHTML = modalHTML;
				
				const modalEl = document.getElementById('payment-summary-modal');
				// Ensure summary modal appears above the new-payment-modal
				modalEl.style.zIndex = '1060';
				const modal = new bootstrap.Modal(modalEl);

				if (canChooseSplit) {
					modalEl.querySelectorAll('input[name="pay-split-choice"]').forEach(radio => {
						radio.addEventListener('change', () => {
							// @ts-ignore
							if (!radio.checked) return;
							// @ts-ignore
							splitChoice = radio.value;
							const split = splitFor(splitChoice);
							const mRow = document.getElementById('split-row-membership');
							const dRow = document.getElementById('split-row-dues');
							if (mRow) { mRow.innerHTML = membershipRow(split.membership); mRow.style.display = split.membership > 0 ? '' : 'none'; }
							if (dRow) { dRow.innerHTML = duesRow(split.afterMembership); dRow.style.display = split.afterMembership > 0 ? '' : 'none'; }
							const noteEl = document.getElementById('split-note');
							if (noteEl) {
								const text = allocationNotes.slice(0, notesBeforeMembership).concat(membershipNote(splitChoice, split.membership) || []).join(' ');
								noteEl.textContent = text;
								noteEl.style.display = text ? '' : 'none';
							}
						});
					});
				}

				// Fix backdrop stacking when opened on top of another modal
				modalEl.addEventListener('shown.bs.modal', () => {
					const backdrops = document.querySelectorAll('.modal-backdrop');
					// @ts-ignore
					if (backdrops.length > 1) backdrops[backdrops.length - 1].style.zIndex = '1055';
				}, { once: true });

				document.getElementById('confirm-payment-btn').onclick = async () => {
					// Validate OR number if needed
					const orInput = document.getElementById('modal_or_number');
					const arInput = document.getElementById('modal_ar_number');

					// @ts-ignore
					if (needsOR && orInput && !orInput.value.trim()) {
						orInput.classList.add('is-invalid');
						return;
					}
					// @ts-ignore
					if (needsAR && arInput && !arInput.value.trim()) {
						arInput.classList.add('is-invalid');
						return;
					}
					if (orInput) orInput.classList.remove('is-invalid');
					if (arInput) arInput.classList.remove('is-invalid');

					// @ts-ignore
					payload.or_number = orInput ? orInput.value.trim() : '';
					// @ts-ignore
					payload.ar_number = arInput ? arInput.value.trim() : '';
					// @ts-ignore
					payload.payment_method = document.getElementById('modal_payment_method')?.value || 'Cash';
					// @ts-ignore
					payload.reference_number = document.getElementById('modal_reference_number')?.value?.trim() || null;
					// @ts-ignore
					payload.send_email = document.getElementById('send-payment-email-checkbox').checked;
					// How much of the amount settles the membership fee when the officer was asked which comes first.
					if (canChooseSplit) payload.allocation = { membership: splitFor(splitChoice).membership };

					// Validate reference number for non-cash methods
					if (payload.payment_method && payload.payment_method !== 'Cash' && !payload.reference_number) {
						const refInput = document.getElementById('modal_reference_number');
						if (refInput) { refInput.classList.add('is-invalid'); refInput.focus(); }
						return;
					}

					// -- Double-submit guard -------------------------------------------
					const confirmBtn = document.getElementById('confirm-payment-btn');
					// @ts-ignore
					if (confirmBtn.disabled) return; // already in flight
					// @ts-ignore
					confirmBtn.disabled = true;
					confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing...';

					let result;
					if (payload.service_product_id) {
						result = await this.api('process_service_payment', {
							property_id: payload.property_id,
							product_id: payload.service_product_id,
							or_number: payload.or_number,
							payment_method: payload.payment_method,
							payment_date: payload.payment_date,
							reference_number: payload.reference_number || '',
							send_email: payload.send_email
						}, 'POST');
					} else {
						result = await this.api('process_payment', payload, 'POST');
					}
					
					if (result && result.status === 'success') {
						const paymentId = result.payment_id || null;
						const openReceipt = () => {
							if (payload.service_product_id) {
								if (paymentId) this.showPaymentReceiptModal(paymentId, false, true);
								else { App.notify.success('Service payment processed'); this.router(); }
							} else if (payload.car_sticker_type) {
								this.showNotification('Car sticker payment recorded!', 'success');
								setTimeout(() => this.showCarStickerRegistrationModal(payload.property_id, payload.car_sticker_type), 0);
							} else if (result.bond_payment_id && result.dues_payment_id) {
								this.showPaymentReceiptModal(result.bond_payment_id, true, true);
							} else if (paymentId) {
								const isBond = payload.bond_type ? true : false;
								this.showPaymentReceiptModal(paymentId, isBond, true);
							} else {
								App.notify.success(result.message || 'Payment processed successfully');
								this.router();
							}
						};
						const npModal = document.getElementById('new-payment-modal');
						const summaryEl = document.getElementById('payment-summary-modal');
						let pending = (npModal ? 1 : 0) + (summaryEl ? 1 : 0);
						const afterClose = () => {
							pending -= 1;
							if (pending > 0) return;
							setTimeout(openReceipt, 50);
						};
						if (npModal) npModal.addEventListener('hidden.bs.modal', afterClose, { once: true });
						if (summaryEl) summaryEl.addEventListener('hidden.bs.modal', afterClose, { once: true });
						if (npModal) {
							const bsNp = bootstrap.Modal.getInstance(npModal);
							if (bsNp) bsNp.hide();
							else { npModal.remove(); afterClose(); }
						}
						modal.hide();
						if (pending === 0) openReceipt();
					} else {
						// Re-enable button so cashier can correct and retry
						const confirmBtn = document.getElementById('confirm-payment-btn');
						if (confirmBtn) {
							// @ts-ignore
							confirmBtn.disabled = false;
							confirmBtn.innerHTML = '<i class="bi bi-check-circle-fill me-2"></i>Confirm &amp; Process';
						}
						App.notify.error(result?.message || 'Payment failed');
					}
				};

				modalEl.addEventListener('hidden.bs.modal', () => {
					modalContainer.innerHTML = '';
					// Restore body modal-open class if new-payment-modal is still open
					const npModal = document.getElementById('new-payment-modal');
					if (npModal && npModal.classList.contains('show')) {
						document.body.classList.add('modal-open');
					}
				}, { once: true });
				modalEl.addEventListener('shown.bs.modal', () => {
					const orInput = document.getElementById('modal_or_number');
					// @ts-ignore
					if (orInput) { orInput.focus(); orInput.select(); }
					// Toggle reference number field based on payment method
					const methodSelect = document.getElementById('modal_payment_method');
					const refGroup = document.getElementById('reference-number-group');
					const refInput = document.getElementById('modal_reference_number');
					if (methodSelect && refGroup) {
						const toggleRef = () => {
							// @ts-ignore
							const needsRef = methodSelect.value && methodSelect.value !== 'Cash';
							refGroup.style.display = needsRef ? '' : 'none';
							// @ts-ignore
							if (refInput) refInput.required = needsRef;
							// @ts-ignore
							if (!needsRef && refInput) { refInput.value = ''; refInput.classList.remove('is-invalid'); }
						};
						methodSelect.addEventListener('change', toggleRef);
						toggleRef();
					}
				}, { once: true });
				modal.show();
			};

App.showPaymentReceiptModal = async function (paymentId, isBond = false, showSuccessMessage = false) {
				const modalId = 'payment-receipt-modal';
				const action = isBond ? 'get_bond_receipt' : 'get_payment_receipt';
				const title = isBond ? '<span class="badge bg-info me-2">AR</span>Acknowledgement Receipt' : '<span class="badge bg-success me-2">OR</span>Official Receipt';
				const headerBg = isBond ? 'bg-info bg-opacity-10' : 'bg-success bg-opacity-10';
				
				let modalHTML = `
					<div class="modal fade" id="${modalId}" tabindex="-1">
						<div class="modal-dialog modal-lg">
							<div class="modal-content">
								<div class="modal-header ${headerBg}">
									<h5 class="modal-title">${title}</h5>
									<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
								</div>
								<div class="modal-body">
									<iframe src="${this.apiBaseUrl}?action=${action}&payment_id=${paymentId}" width="100%" height="500px" frameborder="0"></iframe>
								</div>
								<div class="modal-footer">
									<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
									<a href="${this.apiBaseUrl}?action=${action}&payment_id=${paymentId}" target="_blank" rel="noopener" class="btn btn-primary"><i class="bi bi-printer me-2"></i>Print / Download</a>
								</div>
							</div>
						</div>
					</div>`;
				
				document.getElementById(modalId)?.remove();
				const holder = document.createElement('div');
				holder.innerHTML = modalHTML;
				document.body.appendChild(holder.firstElementChild);

				const modalEl = document.getElementById(modalId);
				const modal = new bootstrap.Modal(modalEl);

				modalEl.addEventListener('hidden.bs.modal', () => {
					modalEl.remove();
					if (showSuccessMessage) {
						App.notify.success('Payment processed successfully');
						this.router();
					}
				}, { once: true });

				modal.show();
			};

App.showBondReceiptModal = async function (paymentId) {
				// Legacy method - redirect to new method
				this.showPaymentReceiptModal(paymentId, true);
			};

App.showCarStickerRegistrationModal = function (propertyId, stickerType) {
				const stickerRadio = document.querySelector(`input[name="car_sticker_type"][value="${stickerType}"]`);
				const vehicleLabel = stickerRadio?.closest('label')?.querySelector('strong')?.textContent || (stickerType === '4wheel' ? '4-Wheel Vehicle' : '2/3-Wheel Vehicle');
				const currentYear = new Date().getFullYear();
				const modalId = 'car-sticker-register-modal';

				let modalContainer = document.getElementById('modal-container');
				if (!modalContainer) { modalContainer = document.createElement('div'); modalContainer.id = 'modal-container'; document.body.appendChild(modalContainer); }

				modalContainer.innerHTML = `
				<div class="modal fade" id="${modalId}" tabindex="-1" data-bs-backdrop="static">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;box-shadow:0 20px 60px rgba(0,0,0,.25)">
							<div class="modal-header py-3" style="background:linear-gradient(135deg,#f59e0b 0%,#d97706 100%)">
								<h5 class="modal-title text-white fw-bold mb-0">
									<i class="bi bi-car-front-fill me-2"></i>Register Car Sticker
								</h5>
							</div>
							<div class="modal-body px-4 py-3">
								<div class="alert alert-warning small mb-3 py-2">
									<i class="bi bi-info-circle me-1"></i>Payment recorded. Please register the vehicle details for the <strong>${vehicleLabel}</strong> sticker.
								</div>
								<form id="car-sticker-reg-form">
									<input type="hidden" name="property_id" value="${propertyId}">
									<input type="hidden" name="year_issued" value="${currentYear}">
									<div class="row g-3">
										<div class="col-6">
											<label class="form-label fw-semibold small mb-1">Sticker Number <span class="text-danger">*</span></label>
											<input type="number" class="form-control" name="sticker_number" id="csr-sticker-number" required placeholder="e.g. 1001" autofocus>
										</div>
										<div class="col-6">
											<label class="form-label fw-semibold small mb-1">Plate Number</label>
											<input type="text" class="form-control text-uppercase" name="plate_number" id="csr-plate-number" placeholder="e.g. ABC 1234">
											<div class="form-text" style="font-size:.7rem">Leave blank if N/A</div>
										</div>
										<div class="col-12">
											<label class="form-label fw-semibold small mb-1">Vehicle Make & Model <span class="text-danger">*</span></label>
											<input type="text" class="form-control" name="vehicle_make_model" id="csr-vehicle" required placeholder="e.g. Toyota Vios 2020">
										</div>
										<div class="col-12">
											<label class="form-label fw-semibold small mb-1">Vehicle Color</label>
											<input type="text" class="form-control" name="vehicle_color" id="csr-color" placeholder="e.g. White">
										</div>
									</div>
								</form>
							</div>
							<div class="modal-footer border-top-0 px-4 pb-3 pt-0">
								<button type="button" class="btn btn-outline-secondary" id="csr-skip-btn">Skip for Now</button>
								<button type="button" class="btn btn-warning fw-bold" id="csr-save-btn">
									<i class="bi bi-check-lg me-1"></i>Register Sticker
								</button>
							</div>
						</div>
					</div>
				</div>`;

				const modalEl = document.getElementById(modalId);
				const modal = new bootstrap.Modal(modalEl);

				const cleanup = () => {
					modal.hide();
					this.router();
				};

				document.getElementById('csr-skip-btn').addEventListener('click', () => {
					cleanup();
					this.showNotification('Car sticker registration skipped. You can register it later from the Car Stickers page.', 'info');
				});

				document.getElementById('csr-save-btn').addEventListener('click', async () => {
					const form = document.getElementById('car-sticker-reg-form');
					// @ts-ignore
					const stickerNum = form.querySelector('[name="sticker_number"]').value.trim();
					// @ts-ignore
					const vehicle = form.querySelector('[name="vehicle_make_model"]').value.trim();

					if (!stickerNum || !vehicle) {
						if (!stickerNum) form.querySelector('[name="sticker_number"]').classList.add('is-invalid');
						if (!vehicle) form.querySelector('[name="vehicle_make_model"]').classList.add('is-invalid');
						return;
					}
					form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));

					const saveBtn = document.getElementById('csr-save-btn');
					// @ts-ignore
					saveBtn.disabled = true;
					saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

					// @ts-ignore
					const payload = Object.fromEntries(new FormData(form).entries());
					const res = await this.api('save_sticker', payload, 'POST');
					if (res?.status === 'success') {
						this.stickersState.allData = []; // force refresh on next visit
						cleanup();
						this.showNotification('Car sticker registered successfully!', 'success');
					} else {
						// @ts-ignore
						saveBtn.disabled = false;
						saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Register Sticker';
						App.notify.error(res?.message || 'Failed to save sticker.');
					}
				});

				modalEl.addEventListener('shown.bs.modal', () => {
					document.getElementById('csr-sticker-number')?.focus();
				}, { once: true });

				modal.show();
			};

App.renderPaymentsPage = async function (container) {
				if (!this.hasAccess('payments')) return this.renderAccessDenied(container);
				
				const currentYearVal = new Date().getFullYear();
				const currentYear = currentYearVal;
				const currentMonth = new Date().getMonth() + 1;
				if (this.paymentsState.filterMonth === undefined || this.paymentsState.filterMonth === null) this.paymentsState.filterMonth = currentMonth;
				if (this.paymentsState.filterYear === undefined) this.paymentsState.filterYear = currentYear;
				if (!this.paymentsState.filterPaymentType) this.paymentsState.filterPaymentType = 'all';
				
				const { filterMonth, filterYear, filterPaymentType } = this.paymentsState;
				const data = await this.api('get_data', { type: 'payments', month: filterMonth, year: filterYear, payment_type: filterPaymentType }, 'GET');
				if (!data) return;
				this.paymentsState.allData = data.data || [];
				
				const reconciliationData = await this.api('get_payment_reconciliation_status', {}, 'GET');
				const reconciliationMap = reconciliationData?.data || {};

				const payments = this.paymentsState.allData;
				const totalCollected = payments.reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
				const monthlyDues = payments.filter(p => p.payment_type === 'monthly_dues').reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
				const feesBonds = payments.filter(p => p.payment_type !== 'monthly_dues').reduce((sum, p) => sum + parseFloat(p.amount || 0), 0);
				const uniquePayers = new Set(payments.map(p => p.property_id).filter(Boolean)).size;
				const uniqueCashiers = new Set(payments.map(p => p.processed_by_user_id).filter(Boolean)).size;
				const reconciledCount = payments.filter(p => reconciliationMap[p.id]).length;
				const reconPct = payments.length > 0 ? ((reconciledCount / payments.length) * 100).toFixed(0) : 0;

				// Payment breakdown by type
				const paymentsByType = {};
				payments.forEach(p => { const type = p.payment_type || 'Other'; paymentsByType[type] = (paymentsByType[type] || 0) + parseFloat(p.amount || 0); });
				const sortedTypes = Object.entries(paymentsByType).sort((a, b) => b[1] - a[1]);

				const monthName = filterMonth ? new Date(0, filterMonth - 1).toLocaleString('en-US', { month: 'long' }) : 'All Months';
				const periodLabel = filterMonth ? `${monthName} ${filterYear || ''}`.trim() : filterYear ? `All of ${filterYear}` : 'All Time';
				const monthOptions = `<option value="" ${!filterMonth ? 'selected' : ''}>All Months</option>` +
					Array.from({length: 12}, (_, i) => `<option value="${i+1}" ${i+1 === filterMonth ? 'selected' : ''}>${new Date(0, i).toLocaleString('en-US', {month: 'long'})}</option>`).join('');
				const yearsData = await this.api('get_payment_years', {}, 'GET');
				const paymentYears = (yearsData?.data || []).map(Number).filter(y => y <= currentYearVal);
				const yearOptions = `<option value="" ${!filterYear ? 'selected' : ''}>All Years</option>` +
					paymentYears.map(y => `<option value="${y}" ${y === filterYear ? 'selected' : ''}>${y}</option>`).join('');

				// Sort state
				if (!this.paymentsState._sortCol) this.paymentsState._sortCol = 'payment_date';
				if (!this.paymentsState._sortDir) this.paymentsState._sortDir = 'desc';

				// Reconciliation badge builder
				const reconBadge = (p) => {
					const rec = reconciliationMap[p.id];
					if (!rec) return '<span class="badge bg-light text-dark border">Pending</span>';
					const variance = parseFloat(rec.variance) || 0;
					const cls = variance < 0.01 ? 'success' : variance < 100 ? 'warning' : 'danger';
					const txt = variance < 0.01 ? 'Perfect' : `Var: ${this.formatCurrency(variance)}`;
					return `<span class="badge bg-${cls}" title="Reconciled ${new Date(rec.reconciliation_date).toLocaleDateString()} by ${rec.first_name} ${rec.last_name}">\u2714 ${txt}</span>`;
				};

				// Reconciliation filter state
				if (!this.paymentsState._reconFilter) this.paymentsState._reconFilter = 'all';

				// Sort arrow helper
				const sortIcon = (col) => {
					if (this.paymentsState._sortCol !== col) return '<i class="bi bi-arrow-down-up small text-muted opacity-50"></i>';
					return this.paymentsState._sortDir === 'asc' ? '<i class="bi bi-sort-up text-primary"></i>' : '<i class="bi bi-sort-down text-primary"></i>';
				};

				// Row builder
				const buildPaymentRows = (filter = '') => {
					const q = filter.toLowerCase();
					const col = this.paymentsState._sortCol;
					const dir = this.paymentsState._sortDir === 'asc' ? 1 : -1;
					const reconF = this.paymentsState._reconFilter;
					const sorted = [...payments].sort((a, b) => {
						if (col === 'amount') return (parseFloat(a.amount || 0) - parseFloat(b.amount || 0)) * dir;
						if (col === 'payment_date') {
							// @ts-ignore
							const dc = (new Date(a.payment_date) - new Date(b.payment_date)) * dir;
							if (dc !== 0) return dc;
							return (parseInt(b.or_number || 0) - parseInt(a.or_number || 0));
						}
						if (col === 'or_number') return (parseInt(a.or_number || 0) - parseInt(b.or_number || 0)) * dir;
						if (col === 'property') {
							const aKey = `${String(a.block||0).padStart(5,'0')}-${String(a.lot||0).padStart(5,'0')}`;
							const bKey = `${String(b.block||0).padStart(5,'0')}-${String(b.lot||0).padStart(5,'0')}`;
							return aKey.localeCompare(bKey) * dir;
						}
						if (col === 'payment_type') return String(a.payment_type||'').localeCompare(String(b.payment_type||'')) * dir;
						if (col === 'cashier') {
							const aName = ((a.cashier_first_name||'')+ ' '+(a.cashier_last_name||'')).trim();
							const bName = ((b.cashier_first_name||'')+ ' '+(b.cashier_last_name||'')).trim();
							return aName.localeCompare(bName) * dir;
						}
						if (col === 'reconciliation') {
							const aRec = reconciliationMap[a.id] ? 1 : 0;
							const bRec = reconciliationMap[b.id] ? 1 : 0;
							return (aRec - bRec) * dir;
						}
						return String(a[col] || '').localeCompare(String(b[col] || '')) * dir;
					});
					return sorted
						.filter(p => {
							if (reconF === 'reconciled' && !reconciliationMap[p.id]) return false;
							if (reconF === 'pending' && reconciliationMap[p.id]) return false;
							if (q && !(p.payment_date?.includes(q) || String(p.or_number)?.toLowerCase().includes(q) || p.payment_type?.toLowerCase().includes(q) || String(p.amount).includes(q) || (p.owner_first_name + ' ' + p.owner_last_name).toLowerCase().includes(q) || ((p.cashier_first_name || '') + ' ' + (p.cashier_last_name || '')).toLowerCase().includes(q) || (`block ${p.block} lot ${p.lot}`).includes(q))) return false;
							return true;
						})
						.map(p => {
							const propLink = `<span class="fw-semibold">${this.formatBlockLot(p.block, p.lot)}</span>`;
							const owner = `${this.sanitizeHTML(p.owner_first_name || '')} ${this.sanitizeHTML(p.owner_last_name || '')}`.trim();
							const cashier = `${this.sanitizeHTML(p.cashier_first_name || '')} ${this.sanitizeHTML(p.cashier_last_name || '')}`.trim();
							const canEdit = this.hasAccess('payments_edit');
							const canDelete = this.hasAccess('payments_delete');
							const rType = p.receipt_type || (p.payment_type?.includes('bond') ? 'AR' : 'OR');
							const rBadge = rType === 'AR' ? 'bg-info' : 'bg-success';
							const methodBadge = p.payment_method ? `<span class="badge bg-secondary">${this.sanitizeHTML(p.payment_method)}</span>${p.reference_number ? `<br><small class="text-muted" title="Ref#">${this.sanitizeHTML(p.reference_number)}</small>` : ''}` : '<span class="text-muted small">\u2014</span>';
							return `<tr data-pay-id="${p.id}">
								<td class="small">${p.payment_date}</td>
								<td class="fw-semibold"><span class="badge ${rBadge} me-1" style="font-size:0.6rem">${rType}</span>${p.or_number || '\u2014'}</td>
								<td>${propLink}<br><small class="text-muted">${owner}</small></td>
								<td class="col-hide-lg"><span class="badge bg-secondary bg-opacity-25 text-dark">${this.formatStatus(p.payment_type)}</span></td>
								<td class="text-center col-hide-lg">${methodBadge}</td>
								<td class="text-end fw-semibold">${this.formatCurrency(p.amount)}</td>
								<td class="text-center col-hide-xl">${reconBadge(p)}</td>
								<td class="small col-hide-xxl">${cashier || '\u2014'}</td>
								<td class="text-end">
									${canEdit ? `<button class="btn btn-sm btn-outline-primary me-1 payment-edit-btn" data-id="${p.id}" title="Edit payment record"><i class="bi bi-pencil"></i></button>` : ''}
									${canDelete ? `<button class="btn btn-sm btn-outline-danger payment-delete-btn" data-id="${p.id}" title="Delete payment record"><i class="bi bi-trash"></i></button>` : ''}
								</td>
							</tr>`;
						}).join('') || '<tr><td colspan="9" class="text-center text-muted py-4"><i class="bi bi-inbox fs-3 d-block mb-2"></i>No payments found</td></tr>';
				};

				// Type breakdown bars
				const typeBars = sortedTypes.map(([type, amount]) => {
					const pct = totalCollected > 0 ? ((amount / totalCollected) * 100).toFixed(1) : 0;
					const count = payments.filter(p => (p.payment_type || 'Other') === type).length;
					return `<div class="d-flex align-items-center mb-1">
						<span class="small" style="min-width:120px">${this.formatStatus(type)}</span>
						<div class="progress flex-grow-1 mx-2" style="height:6px"><div class="progress-bar bg-success bg-opacity-75" style="width:${pct}%"></div></div>
						<span class="small fw-bold text-nowrap">${this.formatCurrency(amount)} <span class="text-muted">(${count})</span></span>
					</div>`;
				}).join('') || '<div class="text-muted text-center py-2 small">No payments this period</div>';

				container.innerHTML = `
					<!-- Header -->
				<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 pt-3 pb-2 mb-3">
						<div>
							<h1 class="h3 mb-0">Payments</h1>
							<small class="text-muted">${periodLabel} \u2022 ${payments.length} payments</small>
						</div>
						<div class="d-flex flex-wrap gap-2 align-items-center">
							<a href="resources/billing-payments-guide.html#payments" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>
							${this.hasAccess('pos') ? '<button class="btn btn-success fw-bold shadow-sm" id="new-payment-btn" style="font-size:.95rem;padding:.5rem 1.2rem"><i class="bi bi-plus-circle me-1"></i>New Payment</button>' : ''}
							<select id="payment-month-filter" class="form-select form-select-sm" style="width:130px">${monthOptions}</select>
							<select id="payment-year-filter" class="form-select form-select-sm" style="width:90px">${yearOptions}</select>
							<select id="payment-type-filter" class="form-select form-select-sm" style="width:auto">
								<option value="all">All Types</option>
								${this.getLookupOptions('payment_type').map(o => `<option value="${o.lookup_key}" ${filterPaymentType === o.lookup_key ? 'selected' : ''}>${o.label}</option>`).join('')}
							</select>
							<button class="btn btn-sm btn-outline-secondary analytics-toggle-btn d-none" id="payments-charts-toggle" type="button">
								<i class="bi bi-bar-chart-line me-1"></i><span class="toggle-label">${localStorage.getItem('payments_charts_hidden') === '1' ? 'Show' : 'Hide'} Analytics</span> <i class="bi bi-chevron-up"></i>
							</button>
							${['superadmin', 'admin'].includes(this.user.role) ? `<button class="btn btn-outline-secondary btn-sm" id="export-payments-csv"><i class="bi bi-download me-1"></i>Export</button>` : ''}
							${['superadmin', 'auditor'].includes(this.user.role) ? `<button class="btn btn-outline-info btn-sm" id="reconciliation-btn"><i class="bi bi-check2-circle me-1"></i>Reconcile</button>` : ''}
						</div>
					</div>

					<div id="payments-module-guide"></div>

					<!-- Analytics Panel (collapsible) -->
					<div class="analytics-panel collapsed d-none" id="payments-analytics-panel">

					<!-- KPI Strip -->
					<div class="row g-2 mb-3">
						<div class="col-6 col-lg">
							<div class="card border-0 bg-success bg-opacity-10 h-100">
								<div class="card-body py-2 px-3">
									<div class="d-flex align-items-center gap-2">
										<div class="rounded-circle bg-success bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-cash-coin text-success"></i></div>
										<div><div class="text-muted small">Total Collected</div><div class="fw-bold">${this.formatCurrency(totalCollected)}</div></div>
									</div>
								</div>
							</div>
						</div>
						<div class="col-6 col-lg">
							<div class="card border-0 bg-primary bg-opacity-10 h-100">
								<div class="card-body py-2 px-3">
									<div class="d-flex align-items-center gap-2">
										<div class="rounded-circle bg-primary bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-calendar-check text-primary"></i></div>
										<div><div class="text-muted small">Monthly Dues</div><div class="fw-bold">${this.formatCurrency(monthlyDues)}</div></div>
									</div>
								</div>
							</div>
						</div>
						<div class="col-6 col-lg">
							<div class="card border-0 bg-info bg-opacity-10 h-100">
								<div class="card-body py-2 px-3">
									<div class="d-flex align-items-center gap-2">
										<div class="rounded-circle bg-info bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-shield-check text-info"></i></div>
										<div><div class="text-muted small">Fees & Bonds</div><div class="fw-bold">${this.formatCurrency(feesBonds)}</div></div>
									</div>
								</div>
							</div>
						</div>
						<div class="col-6 col-lg">
							<div class="card border-0 bg-warning bg-opacity-10 h-100">
								<div class="card-body py-2 px-3">
									<div class="d-flex align-items-center gap-2">
										<div class="rounded-circle bg-warning bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-people text-warning"></i></div>
										<div><div class="text-muted small">Payers / Cashiers</div><div class="fw-bold">${uniquePayers} / ${uniqueCashiers}</div></div>
									</div>
								</div>
							</div>
						</div>
						<div class="col-6 col-lg">
							<div class="card border-0 bg-secondary bg-opacity-10 h-100">
								<div class="card-body py-2 px-3">
									<div class="d-flex align-items-center gap-2">
										<div class="rounded-circle bg-secondary bg-opacity-25 d-flex align-items-center justify-content-center" style="width:34px;height:34px"><i class="bi bi-check2-circle text-secondary"></i></div>
										<div><div class="text-muted small">Reconciled</div><div class="fw-bold">${reconciledCount}/${payments.length} <small class="text-muted fw-normal">(${reconPct}%)</small></div></div>
									</div>
								</div>
							</div>
						</div>
					</div>

					<!-- Charts + Breakdown Row -->
					<div class="row g-2 mb-3">
						<div class="col-lg-5">
							<div class="card border-0 shadow-sm h-100">
								<div class="card-body py-2 px-3">
									<h6 class="small fw-bold text-muted mb-2"><i class="bi bi-pie-chart me-1"></i>COLLECTION MIX</h6>
									<div style="max-height:150px;display:flex;align-items:center;justify-content:center"><canvas id="payments-type-chart"></canvas></div>
								</div>
							</div>
						</div>
						<div class="col-lg-7">
							<div class="card border-0 shadow-sm h-100">
								<div class="card-body py-2 px-3">
									<h6 class="small fw-bold text-muted mb-2"><i class="bi bi-bar-chart me-1"></i>PAYMENT TYPE BREAKDOWN</h6>
									${typeBars}
								</div>
							</div>
						</div>
					</div>

					</div><!-- /analytics-panel -->

					<!-- Payment Records Table -->
					<div class="card border-0 shadow-sm">
						<div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
							<h6 class="mb-0"><i class="bi bi-table me-1"></i>Payment Records <span class="badge bg-secondary">${payments.length}</span></h6>
							<div class="d-flex flex-wrap gap-2 align-items-center">
								<select class="form-select form-select-sm" style="width:auto;font-size:.75rem" id="payments-recon-filter">
									<option value="all" ${this.paymentsState._reconFilter === 'all' ? 'selected' : ''}>All Status</option>
									<option value="pending" ${this.paymentsState._reconFilter === 'pending' ? 'selected' : ''}>Pending</option>
									<option value="reconciled" ${this.paymentsState._reconFilter === 'reconciled' ? 'selected' : ''}>Reconciled</option>
								</select>
								<input type="text" class="form-control form-control-sm" style="flex:1;min-width:80px;max-width:220px" placeholder="Search..." id="payments-search-input">
							</div>
						</div>
						<div class="card-body p-0">
							<div class="table-responsive" style="max-height:500px;overflow:auto">
								<table class="table table-sm table-hover align-middle mb-0">
									<thead class="table-light sticky-top">
										<tr>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col" data-col="payment_date" title="Sort by date">Date ${sortIcon('payment_date')}</th>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col" data-col="or_number" title="Sort by receipt number">Receipt # ${sortIcon('or_number')}</th>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col" data-col="property" title="Sort by block/lot">Property & Owner ${sortIcon('property')}</th>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col col-hide-lg" data-col="payment_type" title="Sort by type">Type ${sortIcon('payment_type')}</th>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col col-hide-lg" data-col="payment_method" title="Sort by method">Method ${sortIcon('payment_method')}</th>
											<th scope="col" class="text-end pay-sort-col" style="cursor:pointer;user-select:none" data-col="amount" title="Sort by amount">Amount ${sortIcon('amount')}</th>
											<th scope="col" class="text-center pay-sort-col col-hide-xl" style="cursor:pointer;user-select:none" data-col="reconciliation" title="Sort by reconciliation status">Reconciliation ${sortIcon('reconciliation')}</th>
											<th scope="col" style="cursor:pointer;user-select:none" class="pay-sort-col col-hide-xxl" data-col="cashier" title="Sort by cashier">Cashier ${sortIcon('cashier')}</th>
											<th scope="col" class="text-end" style="width:100px">Actions</th>
										</tr>
									</thead>
									<tbody id="payments-items-tbody">${buildPaymentRows()}</tbody>
									<tfoot class="table-light fw-bold">
										<tr>
											<td></td>
											<td></td>
											<td class="text-end">Grand Total:</td>
											<td class="col-hide-lg"></td>
											<td class="col-hide-lg"></td>
											<td class="text-end text-success">${this.formatCurrency(totalCollected)}</td>
											<td class="col-hide-xl"></td>
											<td class="col-hide-xxl"></td>
											<td></td>
										</tr>
									</tfoot>
								</table>
							</div>
						</div>
					</div>`;
				this.renderModuleGuide('payments', 'payments-module-guide');

				// Build edit modal if needed
				if (!document.getElementById('payments-modal')) {
					await this.renderPaymentEditModal();
					const pForm = document.getElementById('payments-form');
					// @ts-ignore
					if (pForm && !pForm._handlerAttached) {
						pForm.addEventListener('submit', (e) => this.handleSavePayment(e));
						// @ts-ignore
						pForm._handlerAttached = true;
					}
				}

				// --- Analytics Toggle ---
				const payToggle = document.getElementById('payments-charts-toggle');
				const payPanel = document.getElementById('payments-analytics-panel');
				if (payToggle && payPanel) {
					payToggle.addEventListener('click', () => {
						const hidden = !payPanel.classList.contains('collapsed');
						payPanel.classList.toggle('collapsed', hidden);
						payToggle.classList.toggle('collapsed', hidden);
						payToggle.querySelector('.toggle-label').textContent = hidden ? 'Show Analytics' : 'Hide Analytics';
						localStorage.setItem('payments_charts_hidden', hidden ? '1' : '0');
					});
				}

				// --- Event Listeners ---
				const newPayBtn = container.querySelector('#new-payment-btn');
				if (newPayBtn) newPayBtn.addEventListener('click', () => this.showNewPaymentModal());

				// @ts-ignore
				container.querySelector('#payment-month-filter').addEventListener('change', (e) => { this.paymentsState.filterMonth = e.target.value === '' ? '' : parseInt(e.target.value, 10); this.paymentsState.currentPage = 1; this.router(); });
				// @ts-ignore
				container.querySelector('#payment-year-filter').addEventListener('change', (e) => { this.paymentsState.filterYear = e.target.value ? parseInt(e.target.value, 10) : ''; this.paymentsState.currentPage = 1; this.router(); });
				container.querySelector('#payment-type-filter').addEventListener('change', (e) => { this.paymentsState.filterPaymentType = e.target.value; this.paymentsState.currentPage = 1; this.router(); });

				// Search
				container.querySelector('#payments-search-input')?.addEventListener('input', (e) => {
					document.getElementById('payments-items-tbody').innerHTML = buildPaymentRows(e.target.value);
					this._attachPaymentRowEvents(container);
				});

				// Sort
				const refreshPayTable = () => {
					// @ts-ignore
					const q = document.getElementById('payments-search-input')?.value || '';
					document.getElementById('payments-items-tbody').innerHTML = buildPaymentRows(q);
					// Update sort icons in all headers
					container.querySelectorAll('.pay-sort-col, th[data-col]').forEach(th => {
						const c = th.dataset.col; if (!c) return;
						const label = th.textContent.replace(/[\u2191\u2193]/g,'').trim();
						const icon = this.paymentsState._sortCol !== c ? '<i class="bi bi-arrow-down-up small text-muted opacity-50"></i>' : this.paymentsState._sortDir === 'asc' ? '<i class="bi bi-sort-up text-primary"></i>' : '<i class="bi bi-sort-down text-primary"></i>';
						th.innerHTML = label + ' ' + icon;
					});
					this._attachPaymentRowEvents(container);
				};
				container.querySelectorAll('th[data-col]').forEach(th => {
					th.addEventListener('click', () => {
						const col = th.dataset.col;
						if (this.paymentsState._sortCol === col) this.paymentsState._sortDir = this.paymentsState._sortDir === 'asc' ? 'desc' : 'asc';
						else { this.paymentsState._sortCol = col; this.paymentsState._sortDir = 'desc'; }
						refreshPayTable();
					});
				});

				// Reconciliation filter
				container.querySelector('#payments-recon-filter')?.addEventListener('change', (e) => {
					this.paymentsState._reconFilter = e.target.value;
					refreshPayTable();
				});

				// Row events
				this._attachPaymentRowEvents(container);

				// Chart
				setTimeout(() => {
					const ctx = document.getElementById('payments-type-chart');
					if (ctx && sortedTypes.length > 0) {
						const colors = ['#198754','#0d6efd','#0dcaf0','#fd7e14','#dc3545','#6f42c1','#20c997','#6c757d'];
						// @ts-ignore
						new Chart(ctx, {
							type: 'doughnut',
							data: { labels: sortedTypes.map(([t]) => this.formatStatus(t)), datasets: [{ data: sortedTypes.map(([, v]) => v), backgroundColor: colors.slice(0, sortedTypes.length), borderWidth: 2, borderColor: this.theme === 'dark' ? '#1a2520' : '#fff' }] },
							options: { responsive: true, maintainAspectRatio: false, cutout: '55%', plugins: { legend: { position: 'right', labels: { color: this.theme === 'dark' ? '#d1fae5' : '#333', usePointStyle: true, pointStyle: 'circle', font: { size: 9 }, padding: 6, boxWidth: 8 } }, tooltip: { callbacks: { label: ctx2 => { const pct = ((ctx2.parsed / totalCollected) * 100).toFixed(1); return `${ctx2.label}: \u20B1${ctx2.parsed.toLocaleString()} (${pct}%)`; } } } } }
						});
					}
				}, 100);

				// Export & reconciliation
				setTimeout(() => this.attachPaymentExportListener(container), 100);
			};

App._attachPaymentRowEvents = function (container) {
				container.querySelectorAll('.payment-edit-btn').forEach(btn => {
					btn.addEventListener('click', (e) => { e.stopPropagation(); this.handleEditAction('payments', btn.dataset.id); });
				});
				container.querySelectorAll('.payment-delete-btn').forEach(btn => {
					btn.addEventListener('click', (e) => {
						e.stopPropagation();
						const item = this.paymentsState.allData.find(p => String(p.id) === btn.dataset.id);
						if (item) this.handleDeleteItem('payments', item.id, `${item.receipt_type || 'OR'}# ${item.or_number || item.id}`);
					});
				});
				// Row-click ? payment overview modal
				container.querySelectorAll('#payments-items-tbody tr[data-pay-id]').forEach(tr => {
					tr.style.cursor = 'pointer';
					tr.addEventListener('click', (e) => {
						if (e.target.closest('button, a, input')) return;
						const payId = tr.dataset.payId;
						if (payId) this.showPaymentOverviewModal(payId);
					});
				});
			};

App.showPaymentOverviewModal = function (payId) {
				const p = this.paymentsState.allData.find(x => String(x.id) === String(payId));
				if (!p) return;
				const rType = p.receipt_type || (p.payment_type?.includes('bond') ? 'AR' : 'OR');
				const owner = `${this.sanitizeHTML(p.owner_first_name || '')} ${this.sanitizeHTML(p.owner_last_name || '')}`.trim() || 'N/A';
				const cashier = `${this.sanitizeHTML(p.cashier_first_name || '')} ${this.sanitizeHTML(p.cashier_last_name || '')}`.trim() || '\u2014';
				const blockLot = this.formatBlockLot(p.block, p.lot);
				const reconStatus = p.reconciliation_status || 'Pending';
				const reconBadge = reconStatus === 'Reconciled' ? 'bg-success' : (reconStatus === 'Disputed' ? 'bg-danger' : 'bg-warning');
				const canEdit = this.hasAccess('payments_edit');
				const canDelete = this.hasAccess('payments_delete');

				// Remove any existing modal
				document.getElementById('payment-overview-modal')?.remove();

				const modal = document.createElement('div');
				modal.innerHTML = `
				<div class="modal fade" id="payment-overview-modal" tabindex="-1">
					<div class="modal-dialog modal-dialog-centered">
						<div class="modal-content">
							<div class="modal-header bg-success bg-opacity-10 border-0">
								<div>
									<h5 class="modal-title mb-0"><i class="bi bi-receipt me-2"></i>Payment Details</h5>
									<small class="text-muted">${rType} #${p.or_number || '\u2014'}</small>
								</div>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="row g-3 mb-3">
									<div class="col-6">
										<div class="text-muted small">Amount</div>
										<div class="fs-4 fw-bold text-success">${this.formatCurrency(p.amount)}</div>
									</div>
									<div class="col-6 text-end">
										<div class="text-muted small">Date</div>
										<div class="fw-semibold">${p.payment_date}</div>
									</div>
								</div>
								<table class="table table-sm table-borderless mb-0">
									<tbody>
										<tr><td class="text-muted" style="width:40%">Property</td><td class="fw-semibold">${blockLot}</td></tr>
										<tr><td class="text-muted">Owner</td><td>${owner}</td></tr>
										<tr><td class="text-muted">Type</td><td><span class="badge bg-secondary bg-opacity-25 text-dark">${this.formatStatus(p.payment_type)}</span></td></tr>
										<tr><td class="text-muted">Receipt</td><td><span class="badge ${rType === 'AR' ? 'bg-info' : 'bg-success'} me-1">${rType}</span>${p.or_number || '\u2014'}</td></tr>
										<tr><td class="text-muted">Reconciliation</td><td><span class="badge ${reconBadge}">${reconStatus}</span></td></tr>
										<tr><td class="text-muted">Processed by</td><td>${cashier}</td></tr>
									</tbody>
								</table>
							</div>
							<div class="modal-footer border-0 justify-content-between">
								<div class="d-flex gap-1">
									<button class="btn btn-outline-primary btn-sm" id="pov-receipt-btn" type="button"><i class="bi bi-printer me-1"></i>View / Print receipt</button>
									${p.property_id ? `<button class="btn btn-outline-info btn-sm" id="pov-view-prop-btn" type="button"><i class="bi bi-house-door me-1"></i>View Property</button>` : ''}
								</div>
								<div>
									${canEdit ? `<button class="btn btn-primary btn-sm me-1" id="pov-edit-btn"><i class="bi bi-pencil me-1"></i>Edit</button>` : ''}
									${canDelete ? `<button class="btn btn-outline-danger btn-sm" id="pov-delete-btn"><i class="bi bi-trash me-1"></i>Delete</button>` : ''}
								</div>
							</div>
						</div>
					</div>
				</div>`;
				document.body.appendChild(modal.firstElementChild);
				const bsModal = new bootstrap.Modal(document.getElementById('payment-overview-modal'));
				document.getElementById('pov-receipt-btn')?.addEventListener('click', () => {
					const isBond = rType === 'AR' || String(p.payment_type || '').toLowerCase().includes('bond');
					this.showPaymentReceiptModal(p.id, isBond, false);
				});
				document.getElementById('pov-view-prop-btn')?.addEventListener('click', () => { bsModal.hide(); window.location.hash = `#/property/${p.property_id}`; });
				document.getElementById('pov-edit-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleEditAction('payments', p.id); });
				document.getElementById('pov-delete-btn')?.addEventListener('click', () => { bsModal.hide(); this.handleDeleteItem('payments', p.id, `${rType}# ${p.or_number || p.id}`); });
				document.getElementById('payment-overview-modal').addEventListener('hidden.bs.modal', () => { document.getElementById('payment-overview-modal')?.remove(); });
				bsModal.show();
			};

App.renderPaymentEditModal = async function () {
                if (document.getElementById('payments-modal')) return;
                const typeOptions = this.buildLookupOptionsHTML('payment_type');

                document.getElementById('modal-container').innerHTML += `
                    <div class="modal fade" id="payments-modal" tabindex="-1">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="payments-modal-title">Edit Payment</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <form id="payments-form">
                                    <div class="modal-body">
                                        <input type="hidden" name="id">
                                        <div class="mb-3"><label class="form-label">Credited to Property</label><select class="form-select" name="property_id" id="payment-property-select" required><option value="">Loading...</option></select></div>
                                        <div class="mb-3"><label class="form-label">OR Number</label><input type="text" class="form-control" name="or_number" required></div>
                                        <div class="mb-3"><label class="form-label">Payment Date</label><input type="date" class="form-control" name="payment_date" required></div>
                                        <div class="mb-3"><label class="form-label">Amount</label><input type="text" class="form-control format-number" name="amount" required></div>
                                        <div class="mb-3"><label class="form-label">Payment Type</label><select class="form-select" name="payment_type">${typeOptions}</select></div>
                                        <div class="mb-3"><label class="form-label">Payment Method</label><select class="form-select" name="payment_method" id="payment-method-select"><option value="">—</option>${this.buildLookupOptionsHTML('payment_method', '')}</select></div>
                                        <div class="mb-3" id="edit-reference-number-group" style="display:none"><label class="form-label">Reference Number</label><input type="text" class="form-control" name="reference_number" id="payment-reference-input" placeholder="GCash/Bank reference number"></div>
                                        <div class="mb-3"><label class="form-label">Processed By</label><div id="cashier-edit-wrapper"><select class="form-select" name="processed_by_user_id" id="payment-cashier-select" required><option value="">Loading...</option></select></div><div id="cashier-readonly-wrapper" style="display:none"><div class="form-control-plaintext fw-semibold" id="cashier-readonly-label"></div><input type="hidden" name="processed_by_user_id" id="payment-cashier-hidden"></div></div>
                                        <div class="payment-audit-meta border-top pt-2 mt-1">
                                            <div class="row g-2" style="font-size:0.72rem;color:#9aa0ac">
                                                <div class="col-6 d-flex flex-column gap-0">
                                                    <span style="font-weight:600;letter-spacing:0.03em;text-transform:uppercase;font-size:0.65rem">Created By</span>
                                                    <span id="pay-creator-name" style="color:#555">—</span>
                                                    <span id="pay-created-at" class="text-muted"></span>
                                                </div>
                                                <div class="col-6 d-flex flex-column gap-0">
                                                    <span style="font-weight:600;letter-spacing:0.03em;text-transform:uppercase;font-size:0.65rem">Last Updated By</span>
                                                    <span id="pay-updater-name" style="color:#555">—</span>
                                                    <span id="pay-updated-at" class="text-muted"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                        <button type="submit" class="btn btn-primary">Save Changes</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>`;
            };

App.handleSavePayment = async function (e) {
				e.preventDefault();
				const form = e.target;
				const formData = new FormData(form);
				const payload = Object.fromEntries(formData.entries());
				// @ts-ignore
				if (payload.amount) payload.amount = payload.amount.replace(/,/g, '');
				
				const result = await this.api('save_payment', payload, 'POST');
				if (result) {
					this.hideModalAndRefresh('payments-modal', result.message, 'payments');
				}
			};

App.exportPaymentsToExcel = function (data) {
				if (typeof XLSX === 'undefined') { App.notify.warning('Excel library not loaded. Please refresh the page.'); return; }
				if (!data || !data.length) { App.notify.warning('No payment data to export.'); return; }

				const st = this.paymentsState;
				const monthNames = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
				const periodLabel = st.filterMonth ? `${monthNames[st.filterMonth]} ${st.filterYear || ''}`.trim() : (st.filterYear ? String(st.filterYear) : 'All Time');
				const typeLabel = st.filterPaymentType !== 'all' ? this.formatStatus(st.filterPaymentType) : 'All Types';
				const totalAmount = data.reduce((s, p) => s + (parseFloat(p.amount) || 0), 0);

				const headerRows = [
					[`${(this.settings && this.settings.company_name) || 'HOA'} \u2014 Payment Log Report`],
					[`Period: ${periodLabel}  |  Type: ${typeLabel}  |  Total Payments: ${data.length}  |  Total Amount: PHP ${totalAmount.toLocaleString('en-PH', {minimumFractionDigits: 2})}`],
					[`Generated: ${new Date().toLocaleString()}`],
					[]
				];

				const colHeaders = ['Payment Date', 'Receipt Type', 'Receipt #', 'Property', 'Owner', 'Payment Type', 'Method', 'Reference #', 'Amount', 'Reconciliation', 'Cashier'];

				const tableRows = data.map(p => {
					const rType = p.receipt_type || (p.payment_type?.includes('bond') ? 'AR' : 'OR');
					const ownerName = ((p.owner_first_name || '') + ' ' + (p.owner_last_name || '')).trim();
					const cashier = ((p.cashier_first_name || '') + ' ' + (p.cashier_last_name || '')).trim();
					return [
						p.payment_date || '',
						rType,
						p.or_number != null ? Number(p.or_number) : '',
						'Blk ' + (p.block || '') + ' Lot ' + (p.lot || ''),
						ownerName,
						this.formatStatus(p.payment_type) || '',
						p.payment_method || '',
						p.reference_number || '',
						parseFloat(p.amount) || 0,
						p.reconciliation_status ? this.formatStatus(p.reconciliation_status) : 'Pending',
						cashier
					];
				});

				const allRows = [...headerRows, colHeaders, ...tableRows];
				const ws = XLSX.utils.aoa_to_sheet(allRows);

				// Format Payment Date column as date
				const dataStartRow = headerRows.length + 1;
				for (let r = dataStartRow; r < allRows.length; r++) {
					const dateCell = XLSX.utils.encode_cell({ r, c: 0 });
					if (ws[dateCell] && ws[dateCell].v) {
						const parts = String(ws[dateCell].v).split('-');
						if (parts.length === 3) {
							const dt = new Date(parseInt(parts[0]), parseInt(parts[1]) - 1, parseInt(parts[2]));
							if (!isNaN(dt.getTime())) {
								ws[dateCell] = { t: 'd', v: dt, z: 'yyyy-mm-dd' };
							}
						}
					}
					// Ensure Receipt # is number type
					const orCell = XLSX.utils.encode_cell({ r, c: 2 });
					if (ws[orCell] && ws[orCell].v !== '' && ws[orCell].v != null) {
						ws[orCell].t = 'n';
					}
					// Ensure Amount is number type
					const amtCell = XLSX.utils.encode_cell({ r, c: 8 });
					if (ws[amtCell]) ws[amtCell].t = 'n';
				}

				ws['!cols'] = [
					{ wch: 14 },  // Payment Date
					{ wch: 12 },  // Receipt Type
					{ wch: 10 },  // Receipt #
					{ wch: 18 },  // Property
					{ wch: 28 },  // Owner
					{ wch: 16 },  // Payment Type
					{ wch: 14 },  // Method
					{ wch: 18 },  // Reference #
					{ wch: 14 },  // Amount
					{ wch: 14 },  // Reconciliation
					{ wch: 28 },  // Cashier
				];

				// @ts-ignore
				ws['!merges'] = [
					{ s: { r: 0, c: 0 }, e: { r: 0, c: 5 } },
					{ s: { r: 1, c: 0 }, e: { r: 1, c: 10 } },
					{ s: { r: 2, c: 0 }, e: { r: 2, c: 5 } },
				];

				const wb = XLSX.utils.book_new();
				XLSX.utils.book_append_sheet(wb, ws, 'Payments');

				const dateStr = new Date().toISOString().slice(0, 10);
				const monthStr = st.filterMonth ? String(st.filterMonth).padStart(2, '0') : 'all';
				const yearStr = st.filterYear || 'all';
				XLSX.writeFile(wb, `HOA_Payments_${yearStr}_${monthStr}_${dateStr}.xlsx`);
				this.showNotification('Excel file exported successfully.', 'success');
			};

App.showPaymentReconciliationModal = async function (payments, container) {
				const modalId = 'reconciliation-modal';
				const existingModal = document.getElementById(modalId);
				if (existingModal) existingModal.remove();
				
				const modal = document.createElement('div');
				modal.className = 'modal fade';
				modal.id = modalId;
				modal.innerHTML = `
					<div class="modal-dialog modal-lg">
						<div class="modal-content">
							<div class="modal-header">
								<h5 class="modal-title">Payment Reconciliation</h5>
								<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
							</div>
							<div class="modal-body">
								<div class="row mb-3">
									<div class="col-md-6">
										<div class="card bg-light">
											<div class="card-body">
												<small class="text-muted">Recorded Total</small>
												<h4 class="text-primary">${this.formatCurrency(payments.reduce((s,p) => s + (parseFloat(p.amount) || 0), 0))}</h4>
												<small class="text-muted">${payments.length} payment(s)</small>
											</div>
										</div>
									</div>
									<div class="col-md-6">
										<div class="card bg-light">
											<div class="card-body">
												<small class="text-muted">Physical Count</small>
												<input type="number" id="physical-count-input" class="form-control form-control-lg" placeholder="Enter physical cash count" step="0.01">
											</div>
										</div>
									</div>
								</div>
								
								<div id="reconciliation-details" class="mb-3">
									<h6>Payment Details to Reconcile</h6>
									<div class="table-responsive">
										<table class="table table-sm table-hover">
											<thead class="table-light">
												<tr>
													<th scope="col">Date</th>
													<th scope="col">OR #</th>
													<th scope="col">Amount</th>
													<th scope="col">Type</th>
													<th scope="col">Property</th>
													<th scope="col" style="width: 60px; text-align: center;">
														<input type="checkbox" id="select-all-payments" class="form-check-input">
													</th>
												</tr>
											</thead>
											<tbody>
												${payments.map((p, 
// @ts-ignore
												i) => `
													<tr>
														<td>${p.payment_date || 'N/A'}</td>
														<td><strong>${p.or_number || 'N/A'}</strong></td>
														<td>${this.formatCurrency(p.amount)}</td>
														<td><span class="badge bg-secondary">${this.formatStatus(p.payment_type)}</span></td>
														<td>Block ${p.block} Lot ${p.lot}</td>
														<td style="text-align: center;"><input type="checkbox" class="payment-reconcile-checkbox form-check-input" data-payment-id="${p.id}"></td>
													</tr>
												`).join('')}
											</tbody>
										</table>
									</div>
								</div>
								
								<div class="alert alert-info" id="reconciliation-status" style="display:none;">
									<i class="bi bi-info-circle"></i> <strong id="reconciliation-message"></strong>
								</div>
								
								<div class="alert alert-light border">
									<small class="text-muted">Reconciliation Notes (optional)</small>
									<textarea id="reconciliation-notes" class="form-control form-control-sm" rows="2" placeholder="Add any notes about this reconciliation..."></textarea>
								</div>
							</div>
							<div class="modal-footer">
								<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
								<button type="button" class="btn btn-primary" id="reconcile-confirm-btn">
									<i class="bi bi-check2-circle"></i> Confirm Reconciliation
								</button>
							</div>
						</div>
					</div>
				`;
				
				document.body.appendChild(modal);
				const bsModal = new bootstrap.Modal(modal);
				bsModal.show();
				
				// Store bsModal reference for closing in event handler
				const self = this;
				const reconcileModal = bsModal;
				
				// Select all functionality
				document.getElementById('select-all-payments')?.addEventListener('change', (e) => {
					document.querySelectorAll('.payment-reconcile-checkbox').forEach(cb => {
						// @ts-ignore
						cb.checked = e.target.checked;
					});
				});
				
				// Physical count validation
				const recordedTotal = payments.reduce((s,p) => s + (parseFloat(p.amount) || 0), 0);
				document.getElementById('physical-count-input')?.addEventListener('input', () => {
					// @ts-ignore
					const physical = parseFloat(document.getElementById('physical-count-input').value) || 0;
					const diff = recordedTotal - physical;
					const status = document.getElementById('reconciliation-status');
					
					if (Math.abs(diff) < 0.01) {
						status.className = 'alert alert-success';
						status.style.display = 'block';
						document.getElementById('reconciliation-message').innerHTML = '<i class="bi bi-check-circle"></i> Perfect match!';
					} else if (Math.abs(diff) < 100) {
						status.className = 'alert alert-warning';
						status.style.display = 'block';
						document.getElementById('reconciliation-message').innerHTML = `<i class="bi bi-exclamation-triangle"></i> Variance: ${this.formatCurrency(Math.abs(diff))}`;
					} else {
						status.className = 'alert alert-danger';
						status.style.display = 'block';
						document.getElementById('reconciliation-message').innerHTML = `<i class="bi bi-x-circle"></i> Large variance: ${this.formatCurrency(Math.abs(diff))}`;
					}
				});
				
				// Confirm reconciliation
				document.getElementById('reconcile-confirm-btn')?.addEventListener('click', async () => {
					const checked = document.querySelectorAll('.payment-reconcile-checkbox:checked');
					// @ts-ignore
					const physical = parseFloat(document.getElementById('physical-count-input').value);
					
					if (checked.length === 0) {
						App.notify.warning('Please select at least one payment to reconcile');
						return;
					}
					
					if (!physical || isNaN(physical)) {
						App.notify.warning('Please enter the physical cash count');
						return;
					}
					
					// @ts-ignore
					const paymentIds = Array.from(checked).map(cb => cb.dataset.paymentId);
					// @ts-ignore
					const notes = document.getElementById('reconciliation-notes')?.value || '';
					
					try {
						const response = await this.api('reconcile_payments', {
							payment_ids: paymentIds,
							physical_count: physical,
							notes: notes
						}, 'POST');
						
						if (response) {
							App.notify.success('Payments reconciled successfully');
							// Properly close the Bootstrap modal
							reconcileModal.hide();
							// Remove modal from DOM after it closes
							setTimeout(() => {
								modal.remove();
								// Remove any remaining modal backdrops
								document.querySelectorAll('.modal-backdrop').forEach(el => el.remove());
								// Re-render the page with container
								if (container) {
									self.renderPaymentsPage(container);
								}
							}, 300); // Wait for modal close animation
						}
					} catch (e) {
						console.error('Reconciliation error:', e);
						App.notify.error('Error: ' + e.message);
					}
				});
			};

App.attachPaymentExportListener = function (container) {
				const exportBtn = document.getElementById('export-payments-csv');
				if (exportBtn) {
					exportBtn.addEventListener('click', () => {
						const filtered = this.paymentsState.allData.filter((p) => {
							if (this.paymentsState.filterMonth && p.payment_date) {
								// @ts-ignore
								const [year, month] = p.payment_date.split('-');
								if (parseInt(month) !== this.paymentsState.filterMonth) return false;
							}
							if (this.paymentsState.filterYear && p.payment_date) {
								const year = p.payment_date.split('-')[0];
								if (parseInt(year) !== this.paymentsState.filterYear) return false;
							}
							if (this.paymentsState.filterPaymentType !== 'all' && p.payment_type !== this.paymentsState.filterPaymentType) {
								return false;
							}
							return true;
						});
						
						this.exportPaymentsToExcel(filtered);
					});
				}
				
				const reconcileBtn = document.getElementById('reconciliation-btn');
				if (reconcileBtn) {
					reconcileBtn.addEventListener('click', () => {
						const filtered = this.paymentsState.allData.filter((p) => {
							if (this.paymentsState.filterMonth && p.payment_date) {
								// @ts-ignore
								const [year, month] = p.payment_date.split('-');
								if (parseInt(month) !== this.paymentsState.filterMonth) return false;
							}
							if (this.paymentsState.filterYear && p.payment_date) {
								const year = p.payment_date.split('-')[0];
								if (parseInt(year) !== this.paymentsState.filterYear) return false;
							}
							if (this.paymentsState.filterPaymentType !== 'all' && p.payment_type !== this.paymentsState.filterPaymentType) {
								return false;
							}
							return true;
						});
						this.showPaymentReconciliationModal(filtered, container);
					});
				}
			};

App.handleBulkEditActionPayments = async function (ids) {
                const modalId = 'bulk-edit-payments-modal';
                
                const paymentTypeOptions = this.buildLookupOptionsHTML('payment_type');
                const usersResult = await this.api('get_users_list', {}, 'GET', false);
                const cashierOptions = usersResult?.data?.map(u => `<option value="${u.id}">${u.first_name} ${u.last_name}</option>`).join('') || '';

                const modalHTML = `
                <div class="modal fade" id="${modalId}" tabindex="-1">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header"><h5 class="modal-title">Bulk Edit ${ids.length} Payments</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                            <div class="modal-body">
                                <p>Only fill the fields you want to change for all selected items.</p>
                                <div class="mb-3">
                                    <label class="form-label">Set Payment Date</label>
                                    <input type="date" id="bulk-payment-date" class="form-control">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Set Payment Type</label>
                                    <select id="bulk-payment-type" class="form-select"><option value="">-- Don't Change --</option>${paymentTypeOptions}</select>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">Set Cashier</label>
                                    <select id="bulk-payment-cashier" class="form-select"><option value="">-- Don't Change --</option>${cashierOptions}</select>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-primary" id="save-bulk-payment-changes">Save Changes</button>
                            </div>
                        </div>
                    </div>
                </div>`;
                
                document.getElementById('modal-container').innerHTML = modalHTML;
                const modalEl = document.getElementById(modalId);
                const modal = new bootstrap.Modal(modalEl);

                document.getElementById('save-bulk-payment-changes').onclick = async () => {
                    const updates = [];
                    // @ts-ignore
                    const newDate = document.getElementById('bulk-payment-date').value;
                    // @ts-ignore
                    const newType = document.getElementById('bulk-payment-type').value;
                    // @ts-ignore
                    const newCashier = document.getElementById('bulk-payment-cashier').value;

                    if (newDate) updates.push({ field: 'payment_date', value: newDate });
                    if (newType) updates.push({ field: 'payment_type', value: newType });
                    if (newCashier) updates.push({ field: 'processed_by_user_id', value: newCashier });
                    
                    if (updates.length === 0) return this.showErrorModal('No changes were specified.');

                    if (await App.notify.confirm(`Are you sure you want to apply these changes to ${ids.length} payment records?`)) {
                        const result = await this.api('bulk_update_payments', { ids, updates }, 'POST');
                        if (result) {
                            modal.hide();
                            App.notify.success(result.message);
                            this.paymentsState.allData = []; this.router();
                        }
                    }
                };
                modalEl.addEventListener('hidden.bs.modal', () => { document.getElementById('modal-container').innerHTML = ''; }, { once: true });
                modal.show();
            };

App._csHardcodedFallback = function () {
                return `<label class="btn btn-outline-warning btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center active">
                    <input type="radio" name="car_sticker_type" value="4wheel" data-cost="200" class="btn-check" checked>
                    <span><i class="bi bi-truck me-2"></i><strong>4-Wheel Vehicle</strong><br><small class="text-muted">Cars, SUVs, vans, trucks</small></span>
                    <span class="badge bg-warning bg-opacity-25 text-warning">${this.formatCurrency(200)}</span>
                </label>
                <label class="btn btn-outline-warning btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center">
                    <input type="radio" name="car_sticker_type" value="2wheel" data-cost="150" class="btn-check">
                    <span><i class="bi bi-bicycle me-2"></i><strong>2/3-Wheel Vehicle</strong><br><small class="text-muted">E-bikes, trikes, motorcycles</small></span>
                    <span class="badge bg-warning bg-opacity-25 text-warning">${this.formatCurrency(150)}</span>
                </label>`;
            };

App.updateTotalAndPayField = function () {
                if (this.isUpdatingPayment) return; // Prevent recursive loops
                this.isUpdatingPayment = true;

                let totalDue = 0;
                const breakdownItems = [];
                const payDuesCheckbox = document.getElementById('pay-dues-checkbox');
                const advanceMonthsInput = document.getElementById('advance-months');
                const membershipCheckbox = document.getElementById('pay-membership-checkbox');
                const selectedBond = document.querySelector('input[name="bond_type"]:checked');

                // @ts-ignore
                if (payDuesCheckbox && (payDuesCheckbox.type === 'hidden' ? payDuesCheckbox.value === '1' : payDuesCheckbox.checked)) {
                    let duesSubtotal = 0;
                    // @ts-ignore
                    document.querySelectorAll('.soa-item').forEach(item => { duesSubtotal += parseFloat(item.dataset.amount); });
                    if (duesSubtotal > 0) {
                        const count = document.querySelectorAll('.soa-item').length;
                        breakdownItems.push({ label: `Unpaid Dues (${count})`, amount: duesSubtotal });
                    }
                    totalDue += duesSubtotal;
                    if (advanceMonthsInput) {
                        // @ts-ignore
                        const months = parseFloat(advanceMonthsInput.value) || 0;
                        const monthlyDue = parseFloat(advanceMonthsInput.dataset.monthlyDue) || 0;
                        const advanceTotal = months * monthlyDue;
                        if (advanceTotal > 0) {
                            breakdownItems.push({ label: `Advance Dues (${months} mo)`, amount: advanceTotal });
                        }
                        totalDue += advanceTotal;
                    }
                }
                
                // @ts-ignore
                if (membershipCheckbox && membershipCheckbox.checked) {
                    const mfAmount = parseFloat(membershipCheckbox.dataset.cost);
                    totalDue += mfAmount;
                    breakdownItems.push({ label: 'Membership Fee', amount: mfAmount });
                }
                
                if (selectedBond) {
                    // @ts-ignore
                    const bondAmount = parseFloat(selectedBond.dataset.cost);
                    totalDue += bondAmount;
                    // @ts-ignore
                    const bondLabel = selectedBond.closest('label')?.querySelector('strong')?.textContent || 'Construction Bond';
                    breakdownItems.push({ label: bondLabel, amount: bondAmount });
                }

                const selectedSticker = document.querySelector('input[name="car_sticker_type"]:checked');
                if (selectedSticker) {
                    // @ts-ignore
                    const stickerAmount = parseFloat(selectedSticker.dataset.cost);
                    totalDue += stickerAmount;
                    // @ts-ignore
                    const stickerLabel = selectedSticker.closest('label')?.querySelector('strong')?.textContent || 'Car Sticker';
                    breakdownItems.push({ label: stickerLabel, amount: stickerAmount });
                }

                const servicePrice = document.getElementById('pos-service-price');
                if (servicePrice) {
                    // @ts-ignore
                    const svcAmount = parseFloat(servicePrice.value) || 0;
                    totalDue += svcAmount;
                    const svcName = document.querySelector('#pos-form p.small strong')?.textContent || 'Service';
                    breakdownItems.push({ label: svcName, amount: svcAmount });
                }

                // Render breakdown
                const breakdownEl = document.getElementById('payment-breakdown');
                if (breakdownEl) {
                    if (breakdownItems.length > 1) {
                        breakdownEl.innerHTML = `
                            <div class="border rounded-3 overflow-hidden">
                                <table class="table table-sm mb-0" style="font-size:0.82rem">
                                    <tbody>
                                        ${breakdownItems.map(item => `<tr><td class="ps-3 py-1" style="color:var(--text-secondary)">${this.sanitizeHTML(item.label)}</td><td class="pe-3 py-1 text-end fw-semibold" style="white-space:nowrap">${this.formatCurrency(item.amount)}</td></tr>`).join('')}
                                    </tbody>
                                </table>
                            </div>`;
                    } else {
                        breakdownEl.innerHTML = '';
                    }
                }

                const totalDueEl = document.getElementById('total-due');
                if (totalDueEl) {
                    if (totalDueEl.tagName === 'INPUT') {
                        // @ts-ignore
                        totalDueEl.value = this.formatCurrency(totalDue);
                    } else {
                        totalDueEl.textContent = this.formatCurrency(totalDue);
                    }
                }
                // @ts-ignore
                document.querySelector('input[name="payment_amount"]').value = totalDue.toFixed(2);
                
                this.isUpdatingPayment = false;
            };

App.handlePosPropertySelect = async function (e) {
				const propertyId = e.target.value;
				const cashierPanel = document.getElementById('cashier-info-panel');
				const transactionDiv = document.getElementById('transaction-selection');
				const form = document.getElementById('pos-form');

				cashierPanel.style.display = 'none';
				transactionDiv.style.display = 'none';
				form.style.display = 'none';

				if (!propertyId) return;

				const result = await this.api('get_pos_data', { property_id: propertyId }, 'GET');
				if (!result || !result.data) return;

				const { property_details, is_new_owner_scenario, monthly_due_amount, bond_status, recent_payments, next_or, next_ar, unpaid_arrears, membership_due } = result.data;

				// Store next receipt numbers for use in the confirmation modal
				this._posNextOR = next_or || 1;
				this._posNextAR = next_ar || 1;

				// Collapse Step 1 and show summary
				const step1Body = document.getElementById('step1-body');
				const step1Summary = document.getElementById('step1-summary');
				const step1SummaryText = document.getElementById('step1-summary-text');
				const step1Chevron = document.getElementById('step1-chevron');
				const selectEl = document.getElementById('property_id_select');
				// @ts-ignore
				const selectedText = selectEl.options[selectEl.selectedIndex]?.text || '';

				step1Body.style.display = 'none';
				step1Summary.style.display = '';
				step1SummaryText.innerHTML = `<i class="bi bi-house-check me-1 text-success"></i>${this.sanitizeHTML(selectedText)}`;
				step1Chevron.className = 'bi bi-chevron-down small';

				// === Build Cashier Info Panel (right side) ===
				// @ts-ignore
				const arrearsColor = property_details.total_arrears > 0 ? 'danger' : 'success';
				// @ts-ignore
				const arrearsIcon = property_details.total_arrears > 0 ? 'exclamation-triangle-fill' : 'check-circle-fill';
				
				// Bond status display
				let bondBadges = '';
				if (bond_status.has_exterior) {
					bondBadges += `<span class="badge me-1" style="font-size:0.7rem;background:var(--bg-success);color:var(--text-success);border:1px solid var(--border-success)"><i class="bi bi-shield-fill-check me-1"></i>Exterior Bond Paid</span>`;
				} else if (bond_status.has_interior) {
					bondBadges += `<span class="badge me-1" style="font-size:0.7rem;background:var(--bg-success);color:var(--text-success);border:1px solid var(--border-success)"><i class="bi bi-shield-fill-check me-1"></i>Interior Bond Paid</span>`;
				} else {
					bondBadges += `<span class="badge me-1" style="font-size:0.7rem;background:var(--bg-subtle);color:var(--text-secondary);border:1px solid var(--border-default)"><i class="bi bi-shield-exclamation me-1"></i>No Bond</span>`;
				}

				// Membership status display
				let membershipBadge = '';
				if (membership_due && (membership_due.balance > 0.01)) {
					membershipBadge = `<span class="badge" style="font-size:0.7rem;background:var(--bg-subtle);color:var(--text-secondary);border:1px solid var(--border-default)"><i class="bi bi-person-exclamation me-1"></i>Membership Unpaid</span>`;
				} else {
					membershipBadge = `<span class="badge" style="font-size:0.7rem;background:var(--bg-success);color:var(--text-success);border:1px solid var(--border-success)"><i class="bi bi-person-check-fill me-1"></i>Member</span>`;
				}

				// Developer-acquired badge
				let developerBadge = '';
				if (Number(property_details.acquired_by_developer) === 1) {
					developerBadge = `<span class="badge" style="font-size:0.7rem;background:var(--bg-info);color:var(--text-info);border:1px solid var(--color-blue-400)"><i class="bi bi-building-gear me-1"></i>Developer-Acquired</span>`;
				}

				// Unpaid arrears list
				let arrearsListHTML = '';
				if (unpaid_arrears && unpaid_arrears.length > 0) {
					arrearsListHTML = `
						<div class="mt-3">
							<button type="button"
								class="btn w-100 d-flex justify-content-between align-items-center px-3 py-2 fw-bold"
								style="background:var(--bg-subtle);border:1.5px solid var(--border-default);border-radius:8px;font-size:0.82rem;color:var(--text-secondary)"
								data-bs-toggle="collapse" data-bs-target="#arrears-collapse" aria-expanded="false">
								<span><i class="bi bi-exclamation-triangle me-2"></i>Unpaid Dues (${unpaid_arrears.length})</span>
								<span class="d-flex align-items-center gap-2">
									<span class="badge" style="background:var(--bg-danger);color:var(--text-danger)">${this.formatCurrency(property_details.total_arrears)}</span>
									<i class="bi bi-chevron-down" style="font-size:0.8rem;transition:transform .2s"></i>
								</span>
							</button>
							<div class="collapse" id="arrears-collapse">
								<div class="border rounded-bottom mt-0" style="max-height:160px;overflow-y:auto;border-top:none!important">
									<table class="table table-sm table-striped mb-0" style="font-size:0.78rem">
										<thead class="table-light"><tr><th scope="col" class="py-1">Month</th><th scope="col" class="py-1 text-end">Amount</th></tr></thead>
										<tbody>${unpaid_arrears.map(a => `<tr><td class="py-1">${a.month_name} ${a.year}</td><td class="py-1 text-end fw-semibold">${this.formatCurrency(a.amount)}</td></tr>`).join('')}</tbody>
									</table>
								</div>
							</div>
						</div>`;
				} else {
					arrearsListHTML = `
						<div class="mt-3">
							<div class="d-flex align-items-center text-success small">
								<i class="bi bi-check-circle-fill me-2"></i><strong>No outstanding dues</strong>
							</div>
						</div>`;
				}

				// Recent payments table
				let recentHTML = '';
				if (recent_payments && recent_payments.length > 0) {
					recentHTML = `
						<div class="mt-3">
							<button type="button"
								class="btn w-100 d-flex justify-content-between align-items-center px-3 py-2 fw-bold"
								style="background:var(--bg-subtle);border:1.5px solid var(--border-default);border-radius:8px;font-size:0.82rem;color:var(--text-primary)"
								data-bs-toggle="collapse" data-bs-target="#recent-collapse" aria-expanded="false">
								<span><i class="bi bi-clock-history me-2"></i>Recent Payments</span>
								<i class="bi bi-chevron-down" style="font-size:0.8rem;transition:transform .2s"></i>
							</button>
							<div class="collapse" id="recent-collapse">
								<div class="border rounded-bottom" style="border-top:none!important">
									<table class="table table-sm table-borderless mb-0" style="font-size:0.78rem">
										<thead class="table-light"><tr><th scope="col" class="py-1">Date</th><th scope="col" class="py-1">Receipt</th><th scope="col" class="py-1">Type</th><th scope="col" class="py-1 text-end">Amount</th></tr></thead>
										<tbody>${recent_payments.map(rp => {
											const rtLabel = rp.receipt_type || 'OR';
											const rtStyle = rtLabel === 'OR'
												? 'background:var(--brand-primary);color:var(--brand-on-primary)'
												: 'background:var(--bg-subtle);color:var(--text-primary);border:1px solid var(--border-default)';
											return `<tr>
												<td class="py-1 text-muted">${rp.payment_date}</td>
												<td class="py-1"><span class="badge" style="font-size:0.65rem;${rtStyle}">${rtLabel}</span> ${rp.or_number || '\u2014'}</td>
												<td class="py-1">${this.formatStatus(rp.payment_type)}</td>
												<td class="py-1 text-end fw-semibold">${this.formatCurrency(rp.amount)}</td>
											</tr>`;
										}).join('')}</tbody>
									</table>
								</div>
							</div>
						</div>`;
				} else {
					recentHTML = `<div class="mt-3"><small class="text-muted"><i class="bi bi-clock-history me-1"></i>No recent payments</small></div>`;
				}

				cashierPanel.innerHTML = `
					<div class="card border-0 shadow" style="background:var(--bg-surface)">
						<div class="card-header py-2 d-flex justify-content-between align-items-center" style="background:var(--brand-primary)">
							<span style="color:var(--brand-on-primary)" class="fw-bold"><i class="bi bi-info-circle-fill me-2"></i>Property Information</span>
							<span class="badge" style="font-size:0.7rem;background:var(--bg-surface);color:var(--text-primary)">${this.sanitizeHTML(property_details.status)}</span>
						</div>
						<div class="card-body p-3">

							<!-- Owner header -->
							<div class="d-flex align-items-center gap-3 mb-2">
								<div class="rounded-circle bg-primary d-flex align-items-center justify-content-center flex-shrink-0" style="width:46px;height:46px">
									<i class="bi bi-person-fill text-white" style="font-size:1.3rem"></i>
								</div>
								<div>
									<div class="fw-bold" style="font-size:1rem;line-height:1.2">${this.sanitizeHTML(property_details.owner_name)}</div>
									<div class="text-muted" style="font-size:0.8rem">
										<i class="bi bi-geo-alt me-1"></i><strong>Block ${property_details.block} Lot ${property_details.lot}</strong>&nbsp;\u2014&nbsp;${property_details.lot_area} sqm
									</div>
								</div>
							</div>

							<!-- Status badges -->
							<div class="d-flex flex-wrap gap-1 mb-3">
								${bondBadges}${membershipBadge}${developerBadge}
							</div>

							<!-- Outstanding balance -->
								<div class="rounded-3 p-3 mb-1" style="background:var(--bg-subtle);border:1px solid var(--border-default)">
									<div>
										<div class="fw-bold" style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.06em;color:var(--text-secondary)">
											Outstanding Balance
										</div>
										<div style="font-size:0.75rem;color:var(--text-muted)">Monthly due: <strong>${this.formatCurrency(property_details.monthly_due)}</strong></div>
									</div>
									<div class="fw-bold" style="font-size:1.6rem;line-height:1;color:var(--text-primary)">${this.formatCurrency(property_details.total_arrears)}</div>
								</div>
							</div>

							${arrearsListHTML}
							${recentHTML}

							<!-- Next receipt numbers \u2014 prominent -->
							<div class="mt-3 pt-2 border-top d-flex align-items-center justify-content-between">
								<span class="text-muted" style="font-size:0.75rem"><i class="bi bi-hash me-1"></i>Next Receipt</span>
								<div class="d-flex gap-2">
									<span class="badge px-3 py-2" style="font-size:0.8rem;letter-spacing:.03em;background:var(--brand-primary);color:var(--brand-on-primary)">OR ${next_or || 1}</span>
									<span class="badge px-3 py-2" style="font-size:0.8rem;letter-spacing:.03em;background:var(--bg-subtle);color:var(--text-primary);border:1px solid var(--border-default)">AR ${next_ar || 1}</span>
								</div>
							</div>
						</div>
					</div>`;
				cashierPanel.style.display = 'block';

				// AI Analysis panel for POS
				// @ts-ignore
				try { const _pos = document.getElementById('pos-ai-panel'); if (_pos && window.HOAInsights) _pos.innerHTML = HOAInsights.pos(property_details, recent_payments) || ''; } catch(e) { console.warn('AI POS:', e); }

				// Transaction type buttons \u2014 Step 2 with collapsible wrapper
				let txBtns = '';
				// Plan-level POS gating removed (single 'community' plan unlocks all transaction types).

				if (is_new_owner_scenario) {
					txBtns += `<button type="button" class="btn btn-outline-primary btn-sm w-100 text-start mb-1 pos-tx-btn" data-type="new_owner">
						<i class="bi bi-person-plus me-2"></i><strong>New Homeowner</strong><br><small class="text-muted">Membership + advance dues</small>
					</button>`;
				}
				if (monthly_due_amount > 0 && !is_new_owner_scenario) {
					txBtns += `<button type="button" class="btn btn-outline-secondary btn-sm w-100 text-start mb-1 pos-tx-btn" data-type="dues">
						<i class="bi bi-calendar-check me-2"></i><strong>Association Dues</strong> <span class="badge ms-1" style="background:var(--brand-primary);color:var(--brand-on-primary);font-size:0.6rem">OR</span><br><small class="text-muted">Settle balance or pay in advance</small>
					</button>`;
				}
				if (!bond_status.has_exterior) {
					txBtns += `<button type="button" class="btn btn-outline-secondary btn-sm w-100 text-start mb-1 pos-tx-btn" data-type="bond">
						<i class="bi bi-shield-check me-2"></i><strong>Construction Bond</strong> <span class="badge ms-1" style="background:var(--bg-subtle);color:var(--text-primary);border:1px solid var(--border-default);font-size:0.6rem">AR</span><br><small class="text-muted">Interior or exterior bond</small>
					</button>`;
				}
				// Other Services from catalog
				if (!this.propertyServicesState.catalog.length) {
					const catRes = await this.api('get_products_services', {}, 'GET');
					this.propertyServicesState.catalog = (catRes?.data || []).filter(p => p.status === 'active');
				}
				txBtns += this._psBuildPosServiceButtons();

				transactionDiv.innerHTML = `
					<div class="card border-0 shadow-sm" id="step2-card">
						<div class="card-header py-2 d-flex justify-content-between align-items-center" id="step2-header" style="cursor:pointer;background:var(--bg-subtle)">
							<h6 class="mb-0"><i class="bi bi-cart me-2"></i>Step 2: Transaction Type</h6>
							<i class="bi bi-chevron-up small" id="step2-chevron"></i>
						</div>
						<div class="card-body p-2" id="step2-body">
							${txBtns || '<p class="text-muted small mb-0">No available transactions for this property.</p>'}
						</div>
						<div class="card-body py-2 px-3" id="step2-summary" style="display:none">
							<div class="d-flex justify-content-between align-items-center">
								<span class="fw-semibold small" id="step2-summary-text"></span>
								<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" id="step2-change-btn" style="font-size:0.7rem"><i class="bi bi-arrow-repeat me-1"></i>Change</button>
							</div>
						</div>
					</div>`;
				transactionDiv.style.display = 'block';

				// Step 2 collapse/expand toggle
				const step2Header = document.getElementById('step2-header');
				const step2Body = document.getElementById('step2-body');
				const step2Summary = document.getElementById('step2-summary');
				const step2Chevron = document.getElementById('step2-chevron');
				const step2ChangeBtn = document.getElementById('step2-change-btn');

				step2Header.addEventListener('click', () => {
					const isCollapsed = step2Body.style.display === 'none';
					step2Body.style.display = isCollapsed ? '' : 'none';
					step2Summary.style.display = isCollapsed ? 'none' : (step2Summary.querySelector('#step2-summary-text')?.textContent ? '' : 'none');
					step2Chevron.className = isCollapsed ? 'bi bi-chevron-up small' : 'bi bi-chevron-down small';
				});

				step2ChangeBtn.addEventListener('click', (ev) => {
					ev.stopPropagation();
					step2Body.style.display = '';
					step2Summary.style.display = 'none';
					step2Chevron.className = 'bi bi-chevron-up small';
					// Reset step 3
					form.style.display = 'none';
					// Remove active from all buttons
					transactionDiv.querySelectorAll('.pos-tx-btn').forEach(b => b.classList.remove('active'));
				});

				transactionDiv.querySelectorAll('.pos-tx-btn').forEach(btn => {
					// @ts-ignore
					btn.onclick = () => {
						transactionDiv.querySelectorAll('.pos-tx-btn').forEach(b => b.classList.remove('active'));
						btn.classList.add('active');

						// Collapse Step 2 and show summary
						// @ts-ignore
						const txLabel = btn.querySelector('strong')?.textContent || btn.dataset.type;
						step2Body.style.display = 'none';
						step2Summary.style.display = '';
						document.getElementById('step2-summary-text').innerHTML = `<i class="bi bi-cart-check me-1 text-success"></i>${this.sanitizeHTML(txLabel)}`;
						step2Chevron.className = 'bi bi-chevron-down small';

						// @ts-ignore
						this.renderPaymentForm(btn.dataset.type, result.data).then(() => {
							const amtInput = document.querySelector('input[name="payment_amount"]');
							// @ts-ignore
							if (amtInput && !amtInput.readOnly) {
								// @ts-ignore
								amtInput.focus();
								// @ts-ignore
								amtInput.select();
							}
						});
					};
				});
			};

App.renderPaymentForm = async function (type, data) {
				const form = document.getElementById('pos-form');
				let formHTML = '';
				const { unpaid_arrears, bond_status, membership_due, monthly_due_amount } = data;

				formHTML = `<div class="card border-0 shadow-sm">
					<div class="card-header py-2" style="background:var(--bg-subtle)">
						<h6 class="mb-0"><i class="bi bi-cash-stack me-2"></i>Step 3: Payment Details</h6>
					</div>
					<div class="card-body p-3 pt-2">`;

				switch(type) {
					case 'new_owner':
						formHTML += `
							<div class="form-check mb-2">
								<input class="form-check-input" type="checkbox" id="pay-membership-checkbox" data-cost="${membership_due.amount}" checked>
								<label class="form-check-label small" for="pay-membership-checkbox"><strong>${membership_due.description}</strong> <span class="text-success">${this.formatCurrency(membership_due.amount)}</span></label>
							</div>
							<div class="d-flex align-items-center gap-2 mb-1">
								<span class="small">Advance dues:</span>
								<input type="number" step="0.01" id="advance-months" class="form-control form-control-sm" style="width:60px" value="12" min="0" max="24" data-monthly-due="${monthly_due_amount}">
								<span class="small">months</span>
								<input type="hidden" id="pay-dues-checkbox" value="1">
							</div>
						`;
						break;
					case 'dues':
						if (unpaid_arrears.length > 0) {
							let arrearItems = unpaid_arrears.map(arrear => `<div class="soa-item d-flex justify-content-between py-1 px-2 border-bottom" data-amount="${arrear.amount}" style="font-size:0.8rem"><span>${arrear.month_name} ${arrear.year}</span><span class="fw-semibond">${this.formatCurrency(arrear.amount)}</span></div>`).join('');
							formHTML += `<div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="pay-dues-checkbox" checked><label class="form-check-label small" for="pay-dues-checkbox"><strong>Unpaid Dues (${unpaid_arrears.length})</strong></label></div><div style="max-height:120px;overflow-y:auto" class="border rounded mb-2">${arrearItems}</div>`;
						} else {
							formHTML += `
								<p class="small text-muted mb-1"><i class="bi bi-check-circle text-success me-1"></i>No outstanding dues.</p>
								<div class="d-flex align-items-center gap-2 mb-1">
									<span class="small">Advance dues:</span>
									<input type="number" step="0.01" id="advance-months" class="form-control form-control-sm" style="width:60px" value="${(membership_due && membership_due.balance > 0.01) ? 0 : 1}" min="0" max="24" data-monthly-due="${monthly_due_amount}">
									<span class="small">months</span>
									<input type="hidden" id="pay-dues-checkbox" value="1">
								</div>`;
						}
						// Membership fee is required before paying dues \u2014 must be settled first
						if (membership_due && membership_due.balance > 0.01) {
							const isMFPartial = (membership_due.paid || 0) > 0;
							formHTML += `
								<div class="mt-3 rounded-3 overflow-hidden" style="border:1.5px solid var(--border-strong)">
									<!-- Header bar -->
									<div class="d-flex justify-content-between align-items-center px-3 py-2" style="background:var(--brand-primary)">
										<span class="fw-bold text-white" style="font-size:0.8rem">
											<i class="bi bi-person-badge-fill me-1"></i>MEMBERSHIP FEE
											${isMFPartial ? '<span class="badge bg-white text-secondary ms-1" style="font-size:0.65rem">PARTIAL PAYMENT</span>' : ''}
										</span>
										<span class="badge bg-white text-dark" style="font-size:0.7rem">REQUIRED</span>
									</div>
									<!-- Body -->
									<div class="p-3" style="background:var(--bg-sunken)">
										<div class="d-flex align-items-start gap-2">
											<input class="form-check-input mt-1 flex-shrink-0" type="checkbox" id="pay-membership-checkbox" data-cost="${membership_due.amount}" checked disabled>
											<div class="w-100">
												${isMFPartial ? `
												<div class="d-flex justify-content-between mb-1" style="font-size:0.8rem">
													<span style="color:var(--text-secondary)">Total Fee</span>
													<span style="color:var(--text-secondary)">${this.formatCurrency(membership_due.required)}</span>
												</div>
												<div class="d-flex justify-content-between mb-1" style="font-size:0.8rem">
													<span style="color:var(--text-secondary)">Already Paid</span>
													<span class="fw-bold" style="color:var(--text-success)">${this.formatCurrency(membership_due.paid)}</span>
												</div>
												<hr class="my-2">
												` : ''}
												<div class="d-flex justify-content-between align-items-center">
													<span class="fw-bold" style="font-size:0.85rem;color:var(--text-secondary)">${isMFPartial ? 'Balance Due' : 'Membership Fee'}</span>
													<span class="fw-bold" style="font-size:1.3rem;color:var(--text-primary)">${this.formatCurrency(membership_due.amount)}</span>
												</div>
												${!isMFPartial ? `<div style="font-size:0.72rem;color:var(--text-muted);margin-top:2px">${membership_due.description}</div>` : ''}
												<div class="mt-2 px-2 py-1 rounded" style="background:var(--bg-warning);font-size:0.72rem;color:var(--text-warning)">
													<i class="bi bi-exclamation-triangle-fill me-1"></i>Must be paid before monthly dues can be settled on a regular basis.
												</div>
											</div>
										</div>
									</div>
								</div>`;
						}
						break;
					case 'bond':
                        let bondHTML = '';
                        // Fetch configurable bond types for display
                        try {
                            const btResp = await this.api('list_bond_types', {}, 'GET');
                            const bondTypes = Array.isArray(btResp?.data) ? btResp.data : [];
                            
                            const paidBonds = [];
                            if (bond_status.has_interior) paidBonds.push('interior');
                            if (bond_status.has_exterior) paidBonds.push('exterior');
                            
                            if (paidBonds.length > 0) {
                                const paidBondNames = bondTypes.filter(bt => paidBonds.includes(bt.code)).map(bt => bt.display_name).join(', ');
                                bondHTML += `<p class="text-success small mb-2"><i class="bi bi-check-circle-fill me-1"></i>Paid: ${paidBondNames}</p>`;
                                const unpaidBonds = bondTypes.filter(bt => !paidBonds.includes(bt.code));
                                let isFirstBond = true;
                                unpaidBonds.forEach(bt => {
                                    const highestPaid = bondTypes.filter(b => paidBonds.includes(b.code)).reduce((max, b) => Math.max(max, parseFloat(b.total_amount)), 0);
                                    const upgradeCost = Math.max(0, parseFloat(bt.total_amount) - highestPaid);
                                    bondHTML += `<label class="btn btn-outline-info btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center${isFirstBond ? ' active' : ''}">
                                        <input type="radio" name="bond_type" value="${bt.code}" data-cost="${upgradeCost}" class="btn-check"${isFirstBond ? ' checked' : ''}>
                                        <span><i class="bi bi-arrow-up-circle me-2"></i><strong>Upgrade to ${this.sanitizeHTML(bt.display_name)}</strong></span>
                                        <span class="badge bg-info bg-opacity-25 text-info">${this.formatCurrency(upgradeCost)}</span>
                                    </label>`;
                                    isFirstBond = false;
                                });
                            } else {
                                let isFirstBond = true;
                                bondTypes.forEach(bt => {
                                    bondHTML += `<label class="btn btn-outline-info btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center${isFirstBond ? ' active' : ''}">
                                        <input type="radio" name="bond_type" value="${bt.code}" data-cost="${bt.total_amount}" class="btn-check"${isFirstBond ? ' checked' : ''}>
                                        <span><i class="bi bi-shield-check me-2"></i><strong>${this.sanitizeHTML(bt.display_name)}</strong></span>
                                        <span class="badge bg-info bg-opacity-25 text-info">${this.formatCurrency(bt.total_amount)}</span>
                                    </label>`;
                                    isFirstBond = false;
                                });
                            }
                        } catch (e) {
                            if (bond_status.has_interior && !bond_status.has_exterior) {
                                bondHTML += `<p class="text-success small mb-2"><i class="bi bi-check-circle-fill me-1"></i>Interior Bond paid.</p>
                                    <label class="btn btn-outline-info btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center active">
                                        <input type="radio" name="bond_type" value="exterior" data-cost="15000" class="btn-check" checked>
                                        <span><i class="bi bi-arrow-up-circle me-2"></i><strong>Upgrade to Exterior Bond</strong></span>
                                        <span class="badge bg-info bg-opacity-25 text-info">${this.formatCurrency(15000)}</span>
                                    </label>`;
                            } else {
                                bondHTML += `<label class="btn btn-outline-info btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center active">
                                    <input type="radio" name="bond_type" value="interior" data-cost="10000" class="btn-check" checked>
                                    <span><i class="bi bi-shield-check me-2"></i><strong>Interior Construction Bond</strong></span>
                                    <span class="badge bg-info bg-opacity-25 text-info">${this.formatCurrency(10000)}</span>
                                </label>
                                <label class="btn btn-outline-info btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center">
                                    <input type="radio" name="bond_type" value="exterior" data-cost="25000" class="btn-check">
                                    <span><i class="bi bi-shield-check me-2"></i><strong>Exterior Construction Bond</strong></span>
                                    <span class="badge bg-info bg-opacity-25 text-info">${this.formatCurrency(25000)}</span>
                                </label>`;
                            }
                        }
						formHTML += bondHTML;
						break;
					case 'service': {
						const activeBtn = document.querySelector('.pos-tx-btn.active.pos-service-btn');
						// @ts-ignore
						const svcName = activeBtn?.dataset.productName || 'Service';
						// @ts-ignore
						const svcPrice = parseFloat(activeBtn?.dataset.productPrice || 0);
						formHTML += `
							<p class="small text-muted mb-2"><i class="bi bi-tag me-1"></i>Service: <strong>${this.sanitizeHTML(svcName)}</strong></p>
							<input type="hidden" id="pos-service-product-id" value="${activeBtn?.
// @ts-ignore
							dataset.productId || ''}">
							<input type="hidden" id="pos-service-price" value="${svcPrice}">
							<div class="text-center py-2 rounded-3 mb-2" style="background:var(--bg-subtle)">
								<div class="text-muted small">Amount</div>
								<div class="fw-bold fs-4">${this.formatCurrency(svcPrice)}</div>
							</div>`;
						break;
					}
					case 'car_sticker': {
						let stickerHTML = '<p class="small text-muted mb-2"><i class="bi bi-car-front-fill me-1"></i>Select vehicle type:</p>';
						try {
							// Ensure products catalog is loaded
							if (!(this.productsServicesState.allData || []).length) {
								const pRes = await this.api('get_products_services', {}, 'GET', false);
								if (pRes) this.productsServicesState.allData = pRes.data || [];
							}
							const csProduct = (this.productsServicesState.allData || []).find(p => p.code === 'CAR_STICKER');
							if (csProduct) {
								const pvRes = await this.api('get_product_variants', { product_id: csProduct.id }, 'POST', false);
								const variants = (pvRes?.data || []).filter(v => v.status === 'active');
								if (variants.length) {
									const icons = { '4WHEEL': 'bi-truck', '2WHEEL': 'bi-bicycle', '3WHEEL': 'bi-bicycle' };
									let isFirst = true;
									variants.forEach(v => {
										const suffix = v.code.replace('CAR_STICKER_', '');
										const icon = icons[suffix] || 'bi-car-front-fill';
										const val = suffix.toLowerCase();
										stickerHTML += `<label class="btn btn-outline-warning btn-sm w-100 text-start mb-1 d-flex justify-content-between align-items-center${isFirst ? ' active' : ''}">
											<input type="radio" name="car_sticker_type" value="${val}" data-cost="${parseFloat(v.unit_amount)}" class="btn-check"${isFirst ? ' checked' : ''}>
											<span><i class="bi ${icon} me-2"></i><strong>${this.sanitizeHTML(v.name)}</strong><br><small class="text-muted">${this.sanitizeHTML(v.description || '')}</small></span>
											<span class="badge bg-warning bg-opacity-25 text-warning">${this.formatCurrency(v.unit_amount)}</span>
										</label>`;
										isFirst = false;
									});
								} else {
									stickerHTML += this._csHardcodedFallback();
								}
							} else {
								stickerHTML += this._csHardcodedFallback();
							}
						} catch (e) {
							stickerHTML += this._csHardcodedFallback();
						}
						formHTML += stickerHTML;
						break;
					}
				}

				formHTML += `
					<!-- -- Payment entry footer -- -->
					<div class="mt-3 rounded-3 p-3 border bg-body-tertiary">

						<!-- Payment breakdown -->
						<div id="payment-breakdown" class="mb-2" style="font-size:0.82rem"></div>

						<!-- Total due display -->
						<div class="text-center mb-3 rounded-3 py-3" style="background:var(--brand-primary)">
							<div style="font-size:0.68rem;text-transform:uppercase;letter-spacing:.12em;font-weight:700;color:var(--brand-on-primary);opacity:.8">Total Due</div>
							<div class="fw-bold" style="font-size:2rem;line-height:1.15;letter-spacing:-.01em;color:var(--brand-on-primary)" id="total-due">\u2014</div>
						</div>

						<!-- Date + Amount row -->
						<div class="row g-2 mb-3">
							<div class="col-6">
								<label class="form-label fw-semibold mb-1 text-muted" style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.06em">
									<i class="bi bi-calendar3 me-1"></i>Transaction Date
								</label>
								<input type="date" class="form-control fw-semibold" name="payment_date" id="pos-payment-date"
									value="${new Date().toISOString().split('T')[0]}"
									max="${new Date().toISOString().split('T')[0]}" required
									style="font-size:0.95rem;height:2.8rem">
							</div>
							<div class="col-6">
								<label class="form-label fw-semibold mb-1 text-muted" style="font-size:0.72rem;text-transform:uppercase;letter-spacing:.06em">
									<i class="bi bi-cash-coin me-1"></i>Amount Tendered
								</label>
								<div class="input-group" style="height:2.8rem">
									<span class="input-group-text fw-bold text-body" style="font-size:1rem">\u20B1</span>
									<input type="text" class="form-control fw-bold" name="payment_amount" required
										placeholder="0.00"
										style="font-size:1.1rem">
								</div>
							</div>
						</div>

						<div class="d-grid">
							<button type="submit" class="btn btn-lg fw-bold" style="font-size:1rem;letter-spacing:.02em;background:var(--brand-primary);color:var(--brand-on-primary)">
								<i class="bi bi-arrow-right-circle-fill me-2"></i>Review Payment
							</button>
						</div>
					</div>
				</div></div>`;
				form.innerHTML = formHTML;
				form.style.display = 'block';
				form.dataset.transactionType = type;
				form.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
				// Focus amount field after DOM settles (called via .then() from tx button)
				// @ts-ignore
				const _focusAmount = () => {
					const amtInput = form.querySelector('input[name="payment_amount"]');
					// @ts-ignore
					if (amtInput && !amtInput.readOnly) { amtInput.focus(); amtInput.select(); }
				};

				form.querySelectorAll('input[type=checkbox], input[type=radio], input#advance-months').forEach(el => {
					el.addEventListener('input', () => this.updateTotalAndPayField());
				});

				// Toggle active class on radio button labels (scoped by name)
				form.querySelectorAll('label.btn input[type=radio]').forEach(radio => {
					radio.addEventListener('change', () => {
						// @ts-ignore
						const groupName = radio.name;
						form.querySelectorAll(`label.btn input[type=radio][name="${groupName}"]`).forEach(r => r.closest('label.btn')?.classList.remove('active'));
						// @ts-ignore
						if (radio.checked) radio.closest('label.btn')?.classList.add('active');
					});
				});

				const paymentAmountInput = form.querySelector('input[name="payment_amount"]');
				if (paymentAmountInput) {
					// Bonds, car stickers, and services have a fixed cost — keep readonly
					if (type === 'bond' || type === 'car_sticker' || type === 'service') {
						// @ts-ignore
						paymentAmountInput.readOnly = true;
						paymentAmountInput.classList.add('bg-light');
					}
					paymentAmountInput.addEventListener('input', () => this.handlePaymentAmountChange());
				}

				this.updateTotalAndPayField();
				return Promise.resolve();
			};

App.handlePaymentAmountChange = function () {
                if (this.isUpdatingPayment) return; // Prevent recursive loops
                this.isUpdatingPayment = true;

                const paymentAmountInput = document.querySelector('input[name="payment_amount"]');
                const advanceMonthsInput = document.getElementById('advance-months');
                const totalDueDisplay = document.getElementById('total-due');
                
                let otherFees = 0;
                const membershipCheckbox = document.getElementById('pay-membership-checkbox');
                // @ts-ignore
                if (membershipCheckbox && membershipCheckbox.checked) {
                    otherFees += parseFloat(membershipCheckbox.dataset.cost) || 0;
                }
                const selectedBond = document.querySelector('input[name="bond_type"]:checked');
                if (selectedBond) {
                    // @ts-ignore
                    otherFees += parseFloat(selectedBond.dataset.cost) || 0;
                }

                // @ts-ignore
                const paymentAmount = parseFloat(paymentAmountInput.value.replace(/,/g, '')) || 0;
                if (totalDueDisplay) {
                    if (totalDueDisplay.tagName === 'INPUT') {
                        // @ts-ignore
                        totalDueDisplay.value = this.formatCurrency(paymentAmount);
                    } else {
                        totalDueDisplay.textContent = this.formatCurrency(paymentAmount);
                    }
                }

                // This logic only applies if the advance months input is currently displayed
                if (advanceMonthsInput) {
                    const monthlyDue = parseFloat(advanceMonthsInput.dataset.monthlyDue) || 0;
                    const amountForDues = paymentAmount - otherFees;
                    
                    if (monthlyDue > 0 && amountForDues >= 0) {
                        const calculatedMonths = amountForDues / monthlyDue;
                        // Use toFixed(2) to handle decimals, then parseFloat to remove trailing .00
                        // @ts-ignore
                        advanceMonthsInput.value = parseFloat(calculatedMonths.toFixed(2));
                    } else {
                        // @ts-ignore
                        advanceMonthsInput.value = 0;
                    }
                }
                
                this.isUpdatingPayment = false;
            };

App.exportTableToCSV = function (filename) {
                const state = this.paymentsState;
                const data = state.allData; 
                if (!data || data.length === 0) {
                    App.notify.warning("No data available to export.");
                    return;
                }

                const columnConfig = {
                    payment_date: { header: 'Date' },
                    or_number: { header: 'OR #' },
                    // @ts-ignore
                    property_info: { header: 'Property', formatter: (val, item) => `${this.formatBlockLot(item.block, item.lot)} (${item.owner_first_name || ''} ${item.owner_last_name || ''})` },
                    payment_type: { header: 'Type', formatter: val => this.formatStatus(val) },
                    amount: { header: 'Amount', formatter: val => this.formatCurrency(val) },
                    // @ts-ignore
                    cashier_name: { header: 'Processed By', formatter: (val, item) => `${item.cashier_first_name || ''} ${item.cashier_last_name || ''}`.trim() }
                };
                
                const columns = state.visibleColumns || Object.keys(columnConfig);
                const headers = columns.map(key => columnConfig[key]?.header || key).join(',');

                const rows = data.map(item => {
                    return columns.map(key => {
                        let cellValue = '';
                        if (columnConfig[key].formatter) {
                            // Use the raw value for currency for better CSV compatibility
                            if (key === 'amount') {
                                cellValue = item[key];
                            } else {
                                cellValue = columnConfig[key].formatter(item[key], item);
                            }
                        } else {
                            cellValue = item[key];
                        }
                        const cleanedValue = ('' + (cellValue === null || cellValue === undefined ? '' : cellValue)).replace(/"/g, '""');
                        return `"${cleanedValue}"`;
                    }).join(',');
                }).join('\n');

                const csvContent = headers + '\n' + rows;
                const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
                const link = document.createElement("a");
                if (link.download !== undefined) {
                    const url = URL.createObjectURL(blob);
                    link.setAttribute("href", url);
                    link.setAttribute("download", filename);
                    link.style.visibility = 'hidden';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                }
            };

