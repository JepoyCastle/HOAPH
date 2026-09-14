// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Discount rules catalog.
 */
App.renderDiscountRulesPage = async function (container) {
                if (!this.isModuleEnabled('discount_rules')) return this.renderModuleDisabled(container, 'discount_rules');
                if (!this.hasAccess('settings')) return this.renderAccessDenied(container);

                const enableDiscounts = this.settings?.enable_discounts === '1';

                container.innerHTML = this.createPageHeader('Discount Rules', [
                    `<a href="resources/billing-payments-guide.html#discounts" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>`,
                    ...(this.hasAccess('settings_edit') ? [{ label: 'Add Discount Rule', icon: 'plus-circle', class: 'dr-add-btn' }] : [])
                ]) + `
                ${!enableDiscounts ? `<div class="alert alert-warning d-flex align-items-center mb-3"><i class="bi bi-exclamation-triangle me-2"></i> Discounts are currently <strong class="ms-1">disabled</strong>. Enable them in <a href="#/settings" class="ms-1">Settings</a> to allow discount application during payments.</div>` : ''}
                <div class="card"><div class="card-bd" id="dr-table-wrap"><div class="text-center py-4"><div class="spinner-border text-primary"></div></div></div></div>`;

                const res = await this.api('get_discount_rules', {}, 'GET');
                if (!res) return;
                this.discountRulesState.allData = res.data || [];
                this._renderDRTable();

                container.querySelector('.dr-add-btn')?.addEventListener('click', () => this._showDRModal());
            };

App._renderDRTable = function () {
                const data = this.discountRulesState.allData;
                const canEdit = this.hasAccess('settings_edit');
                const canDelete = this.hasAccess('settings_delete');
                const wrap = document.getElementById('dr-table-wrap');
                if (!wrap) return;

                if (!data.length) {
                    wrap.innerHTML = '<div class="text-center py-4 text-muted">No discount rules configured yet.</div>';
                    return;
                }

                const typeLabels = { early_payment:'Early Payment', advance_payment:'Advance Payment', senior_citizen:'Senior Citizen', pwd:'PWD', loyalty:'Loyalty', promo:'Promo', custom:'Custom' };
                const typeColors = { early_payment:'success', advance_payment:'primary', senior_citizen:'info', pwd:'info', loyalty:'warning', promo:'danger', custom:'secondary' };

                wrap.innerHTML = `
                <div class="table-responsive">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead><tr>
                            <th scope="col">Name</th><th scope="col">Type</th><th scope="col">Discount</th><th scope="col">Applies To</th><th scope="col">Validity</th><th scope="col">Approval</th><th scope="col">Status</th>${canEdit||canDelete?'<th scope="col" class="text-end">Actions</th>':''}
                        </tr></thead>
                        <tbody>${data.map(d => {
                            const discountDisplay = d.calculation_method==='percentage' ? `${parseFloat(d.discount_value)}%` : this.formatCurrency(d.discount_value);
                            const validRange = d.valid_from||d.valid_until ? `${d.valid_from||'∞'} — ${d.valid_until||'∞'}` : 'Always';
                            return `<tr data-id="${d.id}">
                            <td>${this.sanitizeHTML(d.name)}${d.description?`<br><small class="text-muted">${this.sanitizeHTML(d.description).substring(0,50)}</small>`:''}</td>
                            <td><span class="badge bg-${typeColors[d.discount_type]||'secondary'}">${typeLabels[d.discount_type]||d.discount_type}</span></td>
                            <td><strong>${discountDisplay}</strong> <small class="text-muted">${d.calculation_method==='percentage'?'off':'flat'}</small></td>
                            <td><code>${this.sanitizeHTML(d.applies_to||'ALL')}</code></td>
                            <td><small>${validRange}</small></td>
                            <td>${d.requires_approval==='1'||d.requires_approval===1?'<span class="badge bg-warning">Required</span>':'<span class="text-muted">Auto</span>'}</td>
                            <td><span class="badge bg-${d.status==='active'?'success':d.status==='expired'?'danger':'warning'}" style="cursor:${canEdit?'pointer':'default'}" ${canEdit?`onclick="App._toggleDRStatus(${d.id})"`:''}>${d.status}</span></td>
                            ${canEdit||canDelete?`<td class="text-end text-nowrap">
                                ${canEdit?`<button class="btn btn-sm btn-outline-primary me-1" onclick="App._showDRModal(${d.id})" title="Edit"><i class="bi bi-pencil"></i></button>`:''}
                                ${canDelete?`<button class="btn btn-sm btn-outline-danger" onclick="App._deleteDRItem(${d.id})" title="Delete"><i class="bi bi-trash"></i></button>`:''}
                            </td>`:''}</tr>`;
                        }).join('')}</tbody>
                    </table>
                </div>`;
            };

App._showDRModal = async function (id) {
                const item = id ? this.discountRulesState.allData.find(d => String(d.id) === String(id)) : null;
                const title = item ? 'Edit Discount Rule' : 'Add Discount Rule';

                // Load products for applies_to dropdown if not yet loaded
                if (!this.productsServicesState.allData.length) {
                    const pRes = await this.api('get_products_services', {}, 'GET');
                    if (pRes) this.productsServicesState.allData = pRes.data || [];
                }
                const products = this.productsServicesState.allData || [];

                const modalHtml = `
                <div class="modal fade" id="dr-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title">${title}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <form id="dr-form">
                        <div class="modal-body">
                            <input type="hidden" name="id" value="${item?.id||''}">
                            <div class="row g-3">
                                <div class="col-md-8">
                                    <label class="form-label">Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="name" value="${this.sanitizeHTML(item?.name||'')}" required maxlength="150">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Discount Type</label>
                                    <select class="form-select" name="discount_type" id="dr-type">
                                        ${['early_payment','advance_payment','senior_citizen','pwd','loyalty','promo','custom'].map(t => `<option value="${t}" ${item?.discount_type===t?'selected':''}>${t.replace(/_/g,' ').replace(/\b\w/g,c=>c.toUpperCase())}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Description</label>
                                    <textarea class="form-control" name="description" rows="2">${this.sanitizeHTML(item?.description||'')}</textarea>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Calculation Method</label>
                                    <select class="form-select" name="calculation_method" id="dr-calc">
                                        <option value="percentage" ${item?.calculation_method==='percentage'?'selected':''}>Percentage (%)</option>
                                        <option value="fixed_amount" ${item?.calculation_method==='fixed_amount'?'selected':''}>Fixed Amount (₱)</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Discount Value <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <input type="number" class="form-control" name="discount_value" value="${item?.discount_value||''}" step="0.01" min="0.01" required>
                                        <span class="input-group-text" id="dr-value-unit">${item?.calculation_method==='fixed_amount'?'₱':'%'}</span>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Applies To</label>
                                    <select class="form-select" name="applies_to">
                                        <option value="ALL" ${item?.applies_to==='ALL'?'selected':''}>All Products</option>
                                        <option value="MONTHLY_DUES" ${(!item||item?.applies_to==='MONTHLY_DUES')?'selected':''}>Monthly Dues</option>
                                        ${products.filter(p=>p.code!=='MONTHLY_DUES').map(p => `<option value="${this.sanitizeHTML(p.code)}" ${item?.applies_to===p.code?'selected':''}>${this.sanitizeHTML(p.name)}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-md-3" id="dr-advance-wrap" style="${item?.discount_type==='advance_payment'?'':'display:none'}">
                                    <label class="form-label">Min Months Advance</label>
                                    <input type="number" class="form-control" name="min_months_advance" value="${item?.min_months_advance||''}" min="1" placeholder="e.g. 3">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Valid From</label>
                                    <input type="date" class="form-control" name="valid_from" value="${item?.valid_from||''}">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Valid Until</label>
                                    <input type="date" class="form-control" name="valid_until" value="${item?.valid_until||''}">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Max Uses / Property</label>
                                    <input type="number" class="form-control" name="max_uses_per_property" value="${item?.max_uses_per_property||''}" min="1" placeholder="Unlimited">
                                </div>
                                <div class="col-md-4">
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="checkbox" name="requires_approval" id="dr-approval" value="1" ${item?.requires_approval!=='0'?'checked':''}>
                                        <label class="form-check-label" for="dr-approval">Requires Approval</label>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i> Save</button>
                        </div>
                    </form>
                </div></div></div>`;

                document.getElementById('modal-container').innerHTML = modalHtml;
                const modal = new bootstrap.Modal(document.getElementById('dr-modal'));

                // Toggle advance months field visibility
                document.getElementById('dr-type')?.addEventListener('change', (e) => {
                    // @ts-ignore
                    document.getElementById('dr-advance-wrap').style.display = e.target.value==='advance_payment' ? '' : 'none';
                });
                // Update value unit label
                document.getElementById('dr-calc')?.addEventListener('change', (e) => {
                    // @ts-ignore
                    document.getElementById('dr-value-unit').textContent = e.target.value==='fixed_amount' ? '₱' : '%';
                });

                document.getElementById('dr-form').addEventListener('submit', async (e) => {
                    e.preventDefault();
                    // @ts-ignore
                    const fd = Object.fromEntries(new FormData(e.target).entries());
                    // @ts-ignore
                    fd.requires_approval = document.getElementById('dr-approval').checked ? 1 : 0;
                    const result = await this.api('save_discount_rule', fd, 'POST');
                    if (result) {
                        modal.hide();
                        this.showToast(result.message, 'success');
                        const fresh = await this.api('get_discount_rules', {}, 'GET');
                        if (fresh) { this.discountRulesState.allData = fresh.data || []; this._renderDRTable(); }
                    }
                });

                modal.show();
            };

App._toggleDRStatus = async function (id) {
                const result = await this.api('toggle_discount_rule_status', { id }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    const item = this.discountRulesState.allData.find(d => String(d.id) === String(id));
                    if (item) item.status = result.new_status;
                    this._renderDRTable();
                }
            };

App._deleteDRItem = async function (id) {
                const item = this.discountRulesState.allData.find(d => String(d.id) === String(id));
                if (!await App.notify.confirm(`Delete "${item?.name || id}"? This cannot be undone.`)) return;
                const result = await this.api('delete_discount_rule', { id }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    this.discountRulesState.allData = this.discountRulesState.allData.filter(d => d.id != id);
                    this._renderDRTable();
                }
            };
