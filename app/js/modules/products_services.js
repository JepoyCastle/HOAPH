// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Products & services catalog and variants.
 */
App.renderProductsServicesPage = async function (container) {
                if (!this.isModuleEnabled('products_services')) return this.renderModuleDisabled(container, 'products_services');
                if (!this.hasAccess('settings')) return this.renderAccessDenied(container);

                container.innerHTML = this.createPageHeader('Products & Services Catalog', [
                    `<a href="resources/billing-payments-guide.html#products" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>`,
                    ...(this.hasAccess('settings_edit') ? [{ label: 'Add Product/Service', icon: 'plus-circle', class: 'ps-add-btn' }] : [])
                ]) + `<div class="card"><div class="card-bd" id="ps-table-wrap"><div class="text-center py-4"><div class="spinner-border text-primary"></div></div></div></div>`;

                const res = await this.api('get_products_services', {}, 'GET');
                if (!res) return;
                this.productsServicesState.allData = res.data || [];
                this._renderPSTable();

                container.querySelector('.ps-add-btn')?.addEventListener('click', () => this._showPSModal());
            };

App._renderPSTable = function () {
                const data = this.productsServicesState.allData;
                const canEdit = this.hasAccess('settings_edit');
                const canDelete = this.hasAccess('settings_delete');
                const wrap = document.getElementById('ps-table-wrap');
                if (!wrap) return;

                if (!data.length) {
                    wrap.innerHTML = '<div class="text-center py-4 text-muted">No products or services configured yet.</div>';
                    return;
                }

                const catLabels = { dues:'Dues', fee:'Fee', bond:'Bond', penalty:'Penalty', service:'Service', other:'Other' };
                const pricingLabels = { per_sqm:'Per SQM', fixed:'Fixed', variable:'Variable' };

                wrap.innerHTML = `
                <div class="table-responsive">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead><tr>
                            <th scope="col">Code</th><th scope="col">Name</th><th scope="col">Category</th><th scope="col">Pricing</th><th scope="col">Amount</th><th scope="col">Recurring</th><th scope="col">Status</th>${canEdit||canDelete ? '<th scope="col" class="text-end">Actions</th>' : ''}
                        </tr></thead>
                        <tbody>${data.map(p => {
                            const vc = parseInt(p.variants_count) || 0;
                            const hv = String(p.has_variants) === '1';
                            const variantBadge = hv ? `<span class="badge bg-info bg-opacity-10 text-info ms-1" style="font-size:0.65rem;cursor:pointer" onclick="App._showVariantsPanel(${p.id})" title="Manage variants"><i class="bi bi-diagram-3 me-1"></i>${vc} variant${vc !== 1 ? 's' : ''}</span>` : '';
                            const amountCol = hv ? `<em class="text-muted">See variants</em>` : p.pricing_type === 'per_sqm' ? this.formatCurrency(p.unit_amount) + '/sqm' : p.pricing_type === 'variable' ? '<em>Variable</em>' : this.formatCurrency(p.unit_amount);
                            return `<tr data-id="${p.id}">
                            <td><code>${this.sanitizeHTML(p.code)}</code></td>
                            <td>${this.sanitizeHTML(p.name)}${variantBadge}${p.description ? `<br><small class="text-muted">${this.sanitizeHTML(p.description).substring(0,60)}</small>` : ''}</td>
                            <td><span class="badge bg-secondary">${catLabels[p.category]||p.category}</span></td>
                            <td>${pricingLabels[p.pricing_type]||p.pricing_type}</td>
                            <td>${amountCol}</td>
                            <td>${p.is_recurring==='1'||p.is_recurring===1 ? `<span class="badge bg-info">${p.recurrence_interval||'Yes'}</span>` : '—'}</td>
                            <td><span class="badge bg-${p.status==='active'?'success':'warning'}" style="cursor:${canEdit?'pointer':'default'}" ${canEdit?`onclick="App._togglePSStatus(${p.id})"`:''}>${p.status}</span></td>
                            ${canEdit||canDelete? `<td class="text-end text-nowrap">
                                ${hv||canEdit?`<button class="btn btn-sm btn-outline-info me-1" onclick="App._showVariantsPanel(${p.id})" title="Manage Variants"><i class="bi bi-diagram-3"></i></button>`:''}
                                ${canEdit?`<button class="btn btn-sm btn-outline-primary me-1" onclick="App._showPSModal(${p.id})" title="Edit"><i class="bi bi-pencil"></i></button>`:''}
                                ${canDelete?`<button class="btn btn-sm btn-outline-danger" onclick="App._deletePSItem(${p.id})" title="Delete"><i class="bi bi-trash"></i></button>`:''}
                            </td>`:''}</tr>`;
                        }).join('')}</tbody>
                    </table>
                </div>`;
            };

App._showPSModal = async function (id) {
                const item = id ? this.productsServicesState.allData.find(p => String(p.id) === String(id)) : null;
                const title = item ? 'Edit Product/Service' : 'Add Product/Service';

                // Fetch COA accounts for GL dropdown
                let coaOptions = '<option value="">— None —</option>';
                try {
                    const coaRes = await this.api('get_chart_of_accounts');
                    const accounts = (coaRes?.data || []).filter(a => !parseInt(a.is_header));
                    const groups = {};
                    accounts.forEach(a => {
                        const t = (a.account_type || 'other').charAt(0).toUpperCase() + (a.account_type || 'other').slice(1);
                        if (!groups[t]) groups[t] = [];
                        groups[t].push(a);
                    });
                    for (const [group, accts] of Object.entries(groups)) {
                        coaOptions += `<optgroup label="${group}">`;
                        accts.forEach(a => {
                            const sel = item?.gl_account === a.code ? 'selected' : '';
                            coaOptions += `<option value="${a.code}" ${sel}>${a.code} – ${this.sanitizeHTML(a.name)}</option>`;
                        });
                        coaOptions += `</optgroup>`;
                    }
                } catch (e) { /* COA not available — text fallback handled below */ }

                const modalHtml = `
                <div class="modal fade" id="ps-modal" tabindex="-1"><div class="modal-dialog modal-lg"><div class="modal-content">
                    <div class="modal-header"><h5 class="modal-title">${title}</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <form id="ps-form">
                        <div class="modal-body">
                            <input type="hidden" name="id" value="${item?.id||''}">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Code <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="code" value="${this.sanitizeHTML(item?.code||'')}" required maxlength="50" ${item?'readonly':''}>
                                    ${item?'<small class="text-muted">Code cannot be changed after creation</small>':''}
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label">Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="name" value="${this.sanitizeHTML(item?.name||'')}" required maxlength="150">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Description</label>
                                    <textarea class="form-control" name="description" rows="2">${this.sanitizeHTML(item?.description||'')}</textarea>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Category</label>
                                    <select class="form-select" name="category">
                                        ${['dues','fee','bond','penalty','service','other'].map(c => `<option value="${c}" ${item?.category===c?'selected':''}>${c.charAt(0).toUpperCase()+c.slice(1)}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Pricing Type</label>
                                    <select class="form-select" name="pricing_type" id="ps-pricing-type">
                                        <option value="fixed" ${item?.pricing_type==='fixed'?'selected':''}>Fixed Amount</option>
                                        <option value="per_sqm" ${item?.pricing_type==='per_sqm'?'selected':''}>Per SQM (lot area)</option>
                                        <option value="variable" ${item?.pricing_type==='variable'?'selected':''}>Variable (entered at payment)</option>
                                    </select>
                                </div>
                                <div class="col-md-4" id="ps-amount-wrap">
                                    <label class="form-label">Unit Amount (₱)</label>
                                    <input type="number" class="form-control" name="unit_amount" value="${item?.unit_amount||'0.00'}" step="0.01" min="0">
                                    <small class="text-muted" id="ps-amount-hint">${item?.pricing_type==='per_sqm'?'Rate per square meter':'Fixed amount'}</small>
                                </div>
                                <div class="col-md-3">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="has_variants" id="ps-has-variants" value="1" ${String(item?.has_variants)==='1'?'checked':''}>
                                        <label class="form-check-label" for="ps-has-variants">Has Variants</label>
                                    </div>
                                    <small class="text-muted" style="font-size:0.7rem">Enable sub-items with different prices</small>
                                </div>
                                <div class="col-md-3">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="requires_good_standing" id="ps-good-standing" value="1" ${String(item?.requires_good_standing)==='1'?'checked':''}>
                                        <label class="form-check-label" for="ps-good-standing">Good Standing Only</label>
                                    </div>
                                    <small class="text-muted" style="font-size:0.7rem">Only homeowners with no overdue dues can purchase</small>
                                </div>
                                <div class="col-md-3">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="is_recurring" id="ps-recurring" value="1" ${item?.is_recurring==='1'||item?.is_recurring===1?'checked':''}>
                                        <label class="form-check-label" for="ps-recurring">Recurring</label>
                                    </div>
                                </div>
                                <div class="col-md-3" id="ps-interval-wrap" style="${item?.is_recurring==='1'||item?.is_recurring===1?'':'display:none'}">
                                    <label class="form-label">Interval</label>
                                    <select class="form-select" name="recurrence_interval">
                                        ${['monthly','quarterly','semi_annual','annual'].map(i => `<option value="${i}" ${item?.recurrence_interval===i?'selected':''}>${i.replace('_',' ')}</option>`).join('')}
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Sort Order</label>
                                    <input type="number" class="form-control" name="sort_order" value="${item?.sort_order||0}" min="0">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">GL Account</label>
                                    <select class="form-select" name="gl_account">
                                        ${coaOptions}
                                    </select>
                                    <small class="text-muted">COA account for journal entry posting</small>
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
                const modal = new bootstrap.Modal(document.getElementById('ps-modal'));

                // Toggle recurring interval visibility
                document.getElementById('ps-recurring')?.addEventListener('change', (e) => {
                    // @ts-ignore
                    document.getElementById('ps-interval-wrap').style.display = e.target.checked ? '' : 'none';
                });
                // Update amount hint on pricing type change
                document.getElementById('ps-pricing-type')?.addEventListener('change', (e) => {
                    const hint = document.getElementById('ps-amount-hint');
                    // @ts-ignore
                    if(hint) hint.textContent = e.target.value==='per_sqm'?'Rate per square meter':e.target.value==='variable'?'Amount set at payment time':'Fixed amount';
                });

                document.getElementById('ps-form').addEventListener('submit', async (e) => {
                    e.preventDefault();
                    // @ts-ignore
                    const fd = Object.fromEntries(new FormData(e.target).entries());
                    // @ts-ignore
                    fd.is_recurring = document.getElementById('ps-recurring').checked ? 1 : 0;
                    fd.has_variants = document.getElementById('ps-has-variants').checked ? 1 : 0;
                    fd.requires_good_standing = document.getElementById('ps-good-standing').checked ? 1 : 0;
                    const result = await this.api('save_product_service', fd, 'POST');
                    if (result) {
                        modal.hide();
                        this.showToast(result.message, 'success');
                        const fresh = await this.api('get_products_services', {}, 'GET');
                        if (fresh) { this.productsServicesState.allData = fresh.data || []; this._renderPSTable(); }
                    }
                });

                modal.show();
            };

App._togglePSStatus = async function (id) {
                const result = await this.api('toggle_product_service_status', { id }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    const item = this.productsServicesState.allData.find(p => String(p.id) === String(id));
                    if (item) item.status = result.new_status;
                    this._renderPSTable();
                }
            };

App._deletePSItem = async function (id) {
                const item = this.productsServicesState.allData.find(p => String(p.id) === String(id));
                if (!await App.notify.confirm(`Delete "${item?.name || id}"? This cannot be undone.`)) return;
                const result = await this.api('delete_product_service', { id }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    this.productsServicesState.allData = this.productsServicesState.allData.filter(p => p.id != id);
                    this._renderPSTable();
                }
            };

App._showVariantsPanel = async function (productId) {
                const product = this.productsServicesState.allData.find(p => String(p.id) === String(productId));
                if (!product) return;
                const canEdit = this.hasAccess('settings_edit');
                const canDelete = this.hasAccess('settings_delete');

                // List of default products that should not allow variants
                const noVariantCodes = [
                    'MONTHLY_DUES', 'MEMBERSHIP_FEE',
                    'BOND_INTERIOR', 'BOND_EXTERIOR',
                    'BOND_NR_INTERIOR', 'BOND_NR_EXTERIOR'
                ];
                const blockVariants = noVariantCodes.includes(product.code);

                const modalHtml = `
                    <div class="modal-body p-0">
                        <div class="px-4 py-3 border-bottom" style="background:var(--bg-subtle)">
                            <div class="d-flex align-items-center gap-2">
                                <code class="fs-6">${this.sanitizeHTML(product.code)}</code>
                                <span class="badge bg-secondary">${this.sanitizeHTML(product.category)}</span>
                                <span class="badge bg-${product.status === 'active' ? 'success' : 'warning'}">${product.status}</span>
                            </div>
                            <div class="text-muted small mt-1">${this.sanitizeHTML(product.description || 'No description')}</div>
                        </div>
                        <div class="px-4 py-3">
                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="mb-0"><i class="bi bi-diagram-3 me-1"></i>Variants</h6>
                                ${canEdit && !blockVariants ? '<button type="button" class="btn btn-sm btn-primary" id="pv-add-btn"><i class="bi bi-plus-circle me-1"></i>Add Variant</button>' : ''}
                            </div>
                            ${blockVariants ? '<div class="alert alert-warning py-2 small mb-2">Variants are not allowed for this product.</div>' : ''}
                            <div id="pv-list-wrap">
                                <div class="text-center py-3"><div class="spinner-border spinner-border-sm text-primary" role="status"><span class="visually-hidden">Loading...</span></div></div>
                            </div>
                        </div>
                    </div>`;

                this.showModal(`Variants — ${this.sanitizeHTML(product.name)}`, modalHtml, 'lg');

                // Load variants
                const res = await this.api('get_product_variants', { product_id: productId }, 'POST');
                const listWrap = document.getElementById('pv-list-wrap');
                if (!listWrap) return;
                if (!res) { listWrap.innerHTML = '<div class="alert alert-danger py-2 small">Failed to load variants.</div>'; return; }

                const variants = res.data || [];
                this._renderVariantsList(variants, productId, product.code, canEdit && !blockVariants, canDelete);

                if (!blockVariants) {
                    document.getElementById('pv-add-btn')?.addEventListener('click', () => {
                        this._showVariantFormModal(productId, product.code);
                    });
                }
            };

App._renderVariantsList = function (variants, productId, productCode, canEdit, canDelete) {
                const listWrap = document.getElementById('pv-list-wrap');
                if (!listWrap) return;

                if (!variants.length) {
                    listWrap.innerHTML = `<div class="text-center py-4">
                        <i class="bi bi-inbox text-muted" style="font-size:2rem"></i>
                        <div class="text-muted mt-2">No variants configured yet.</div>
                        ${canEdit ? '<div class="text-muted small">Click <strong>Add Variant</strong> to create one.</div>' : ''}
                    </div>`;
                    return;
                }

                listWrap.innerHTML = `
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead><tr>
                                <th scope="col">Code</th>
                                <th scope="col">Name</th>
                                <th scope="col">Amount</th>
                                <th scope="col">Order</th>
                                <th scope="col">Status</th>
                                ${canEdit || canDelete ? '<th scope="col" class="text-end">Actions</th>' : ''}
                            </tr></thead>
                            <tbody>${variants.map(v => {
                                const gsLabel = v.requires_good_standing === null || v.requires_good_standing === undefined
                                    ? '' : (String(v.requires_good_standing) === '1'
                                        ? '<span class="badge bg-info-subtle text-info ms-1" title="Restricted to good standing homeowners"><i class="bi bi-shield-check"></i></span>'
                                        : '<span class="badge bg-secondary-subtle text-secondary ms-1" title="Open to all (overrides parent)"><i class="bi bi-unlock"></i></span>');
                                return `<tr>
                                <td><code class="small">${this.sanitizeHTML(v.code)}</code></td>
                                <td>${this.sanitizeHTML(v.name)}${gsLabel}${v.description ? `<br><small class="text-muted">${this.sanitizeHTML(v.description).substring(0, 50)}</small>` : ''}</td>
                                <td class="fw-semibold">${this.formatCurrency(v.unit_amount)}</td>
                                <td>${v.sort_order}</td>
                                <td><span class="badge bg-${v.status === 'active' ? 'success' : 'warning'}" style="cursor:${canEdit ? 'pointer' : 'default'}" ${canEdit ? `onclick="App._toggleVariantStatus(${v.id}, ${productId}, '${this.sanitizeHTML(productCode)}')" title="Click to toggle status"` : ''}>${v.status}${canEdit ? ' <i class="bi bi-arrow-repeat ms-1"></i>' : ''}</span></td>
                                ${canEdit || canDelete ? `<td class="text-end text-nowrap">
                                    ${canEdit ? `<button class="btn btn-sm btn-outline-primary me-1" onclick="App._showVariantFormModal(${productId}, '${this.sanitizeHTML(productCode)}', ${v.id})" title="Edit"><i class="bi bi-pencil"></i></button>` : ''}
                                    ${canDelete ? `<button class="btn btn-sm btn-outline-danger" onclick="App._deleteVariant(${v.id}, ${productId}, '${this.sanitizeHTML(productCode)}')" title="Delete"><i class="bi bi-trash"></i></button>` : ''}
                                </td>` : ''}
                            </tr>`; }).join('')}</tbody>
                        </table>
                    </div>`;
            };

App._showVariantFormModal = async function (productId, productCode, variantId) {
                // If editing, fetch current variant data from the list
                let variant = null;
                if (variantId) {
                    const res = await this.api('get_product_variants', { product_id: productId }, 'POST');
                    if (res) variant = (res.data || []).find(v => String(v.id) === String(variantId));
                }
                const title = variant ? 'Edit Variant' : 'Add Variant';
                const codePrefix = productCode + '_';

                const formHtml = `
                    <div class="modal-body">
                        <form id="pv-form">
                            <input type="hidden" name="id" value="${variant?.id || ''}">
                            <input type="hidden" name="product_id" value="${productId}">
                            <div class="row g-3">
                                <div class="col-md-7">
                                    <label class="form-label">Code <span class="text-danger">*</span></label>
                                    <div class="input-group">
                                        <span class="input-group-text small">${this.sanitizeHTML(codePrefix)}</span>
                                        <input type="text" class="form-control text-uppercase" name="code_suffix" id="pv-code-suffix" value="${variant ? this.sanitizeHTML(variant.code.replace(codePrefix, '')) : ''}" required maxlength="${50 - codePrefix.length}" placeholder="e.g. 4WHEEL" aria-label="Variant code suffix">
                                    </div>
                                    <small class="text-muted">Full code: <code id="pv-code-preview">${variant ? this.sanitizeHTML(variant.code) : codePrefix}</code></small>
                                </div>
                                <div class="col-md-5">
                                    <label class="form-label">Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="name" value="${this.sanitizeHTML(variant?.name || '')}" required maxlength="150" placeholder="e.g. 4-Wheel Vehicle">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Description</label>
                                    <input type="text" class="form-control" name="description" value="${this.sanitizeHTML(variant?.description || '')}" maxlength="255" placeholder="Optional description">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Unit Amount (₱) <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control" name="unit_amount" value="${variant?.unit_amount || '0.00'}" step="0.01" min="0" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">Sort Order</label>
                                    <input type="number" class="form-control" name="sort_order" value="${variant?.sort_order || 0}" min="0">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Good Standing Requirement</label>
                                    <select class="form-select" name="requires_good_standing" id="pv-good-standing">
                                        <option value="inherit"${variant?.requires_good_standing === null || variant?.requires_good_standing === undefined ? ' selected' : ''}>Follow parent product setting</option>
                                        <option value="1"${String(variant?.requires_good_standing) === '1' ? ' selected' : ''}>Restricted — good standing homeowners only</option>
                                        <option value="0"${variant !== null && String(variant?.requires_good_standing) === '0' ? ' selected' : ''}>Open to all — anyone can purchase</option>
                                    </select>
                                    <small class="text-muted">Choose whether this variant follows the parent product's restriction, or has its own rule</small>
                                </div>
                            </div>
                        </form>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" id="pv-form-cancel">Cancel</button>
                        <button type="button" class="btn btn-primary" id="pv-form-save"><i class="bi bi-check-lg me-1"></i>Save Variant</button>
                    </div>`;

                this.showModal(title, formHtml, 'md');

                // Live code preview
                const suffixInput = document.getElementById('pv-code-suffix');
                const preview = document.getElementById('pv-code-preview');
                suffixInput?.addEventListener('input', () => {
                    const val = (suffixInput.value || '').toUpperCase().replace(/[^A-Z0-9_]/g, '');
                    suffixInput.value = val;
                    if (preview) preview.textContent = codePrefix + val;
                });

                document.getElementById('pv-form-cancel')?.addEventListener('click', () => {
                    this.hideModal();
                    this._showVariantsPanel(productId);
                });

                document.getElementById('pv-form-save')?.addEventListener('click', async () => {
                    const form = document.getElementById('pv-form');
                    if (!form) return;
                    const fd = Object.fromEntries(new FormData(form).entries());

                    // Build full code from prefix + suffix
                    const suffix = (fd.code_suffix || '').toString().toUpperCase().replace(/[^A-Z0-9_]/g, '');
                    if (!suffix || !fd.name) {
                        if (!suffix) suffixInput?.classList.add('is-invalid');
                        if (!fd.name) form.querySelector('[name="name"]')?.classList.add('is-invalid');
                        return;
                    }
                    fd.code = codePrefix + suffix;
                    delete fd.code_suffix;

                    const saveBtn = document.getElementById('pv-form-save');
                    saveBtn.disabled = true;
                    saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving...';

                    const result = await this.api('save_product_variant', fd, 'POST');
                    if (result) {
                        this.showToast(result.message, 'success');
                        this.hideModal();
                        // Refresh parent products list to update variants_count
                        const fresh = await this.api('get_products_services', {}, 'GET');
                        if (fresh) { this.productsServicesState.allData = fresh.data || []; this._renderPSTable(); }
                        this._showVariantsPanel(productId);
                    } else {
                        saveBtn.disabled = false;
                        saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i>Save Variant';
                    }
                });
            };

App._toggleVariantStatus = async function (variantId, productId, productCode) {
                const result = await this.api('toggle_product_variant_status', { id: variantId, product_id: productId }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    this._showVariantsPanel(productId);
                }
            };

App._deleteVariant = async function (variantId, productId, productCode) {
                if (!await App.notify.confirm('Delete this variant? This cannot be undone.')) return;
                const result = await this.api('delete_product_variant', { id: variantId, product_id: productId }, 'POST');
                if (result) {
                    this.showToast(result.message, 'success');
                    // Refresh parent products list to update variants_count
                    const fresh = await this.api('get_products_services', {}, 'GET');
                    if (fresh) { this.productsServicesState.allData = fresh.data || []; this._renderPSTable(); }
                    this._showVariantsPanel(productId);
                }
            };
