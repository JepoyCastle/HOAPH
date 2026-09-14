// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Bond refunds page, filters, CSV/PDF export.
 */
App.renderRefundsPage = async function (container) {
                if (!this.isModuleEnabled('refunds')) return this.renderModuleDisabled(container, 'refunds');
                if (!this.hasAccess('refunds')) return this.renderAccessDenied(container);
                const result = await this.api('get_refund_data', {}, 'GET'); if(!result) return;

                const activeBonds = [];
                const completedBonds = [];

                result.data.forEach(bond => {
                    if (bond.balance > 0.01) {
                        activeBonds.push(bond);
                    } else {
                        completedBonds.push(bond);
                    }
                });

                const activeBondRows = activeBonds.map(bond => `
                    <tr>
                        <td>${bond.first_payment_date}</td>
                        <td>${this.formatBlockLot(bond.block, bond.lot)}<br><small>${this.sanitizeHTML(bond.first_name)} ${this.sanitizeHTML(bond.last_name)}</small></td>
                        <td><span class="badge bg-${bond.bond_type === 'Exterior' ? 'info' : 'secondary'}">${bond.bond_type}</span></td>
                        <td class="text-end">${this.formatCurrency(bond.original_amount)}</td>
                        <td class="text-end text-danger">${this.formatCurrency(bond.non_refundable_fee)}</td>
                        <td class="text-end">${this.formatCurrency(bond.total_refunded)}</td>
                        <td class="text-end fw-bold">${this.formatCurrency(bond.balance)}</td>
                        <td>
                            ${this.hasAccess('refunds_edit') ? `<div class="btn-group">
                                <button class="btn btn-sm btn-primary process-refund-btn" data-property-id="${bond.property_id}" data-primary-payment-id="${bond.primary_payment_id}" data-max-refund="${bond.balance}" data-admin-fee="${bond.non_refundable_fee}">Refund</button>
                                <button class="btn btn-sm btn-danger forfeit-bond-btn" data-property-id="${bond.property_id}" data-primary-payment-id="${bond.primary_payment_id}">Forfeit</button>
                            </div>` : '<span class="text-muted small">View only</span>'}
                        </td>
                    </tr>`).join('') || '<tr><td colspan="8" class="text-center p-4">No active bonds with a refundable balance.</td></tr>';

                const completedBondRows = completedBonds.map(bond => `
                    <tr>
                        <td>${bond.first_payment_date}</td>
                        <td>${this.formatBlockLot(bond.block, bond.lot)}<br><small>${this.sanitizeHTML(bond.first_name)} ${this.sanitizeHTML(bond.last_name)}</small></td>
                        <td><span class="badge bg-${bond.bond_type === 'Exterior' ? 'info' : 'secondary'}">${bond.bond_type}</span></td>
                        <td class="text-end">${this.formatCurrency(bond.original_amount)}</td>
                        <td class="text-end text-danger">${this.formatCurrency(bond.non_refundable_fee)}</td>
                        <td class="text-end">${this.formatCurrency(bond.total_refunded)}</td>
                        <td>
                            <span class="badge bg-${this.getLookupBadgeColor('bond_disposition', bond.disposition)}">
                                ${this.getLookupLabel('bond_disposition', bond.disposition)}
                            </span>
                        </td>
                    </tr>`).join('') || '<tr><td colspan="7" class="text-center p-4">No fully refunded bonds found.</td></tr>';

                let adminRefundsSection = '';
                let allRefundsData = [];
                if (this.hasAccess('refunds_edit')) {
                    const refundsResult = await this.api('get_all_refunds', {}, 'GET');
                    if (refundsResult && refundsResult.data) {
                        allRefundsData = refundsResult.data;
                        const refundRows = allRefundsData.map(r => `
                            <tr>
                                <td>${r.refund_date}</td>
                                <td>${this.formatBlockLot(r.block, r.lot)}<br><small>${r.first_name} ${r.last_name}</small></td>
                                <td>${r.payment_type}</td>
                                <td class="text-end">${this.formatCurrency(r.original_amount)}</td>
                                <td class="text-end">${this.formatCurrency(r.refund_amount)}</td>
                                <td>
                                    <span class="badge bg-${this.getLookupBadgeColor('bond_disposition', r.type)} edit-refund-badge" style="cursor: pointer;" data-refund-id="${r.id}">
                                        ${this.getLookupLabel('bond_disposition', r.type)}
                                    </span>
                                </td>
                                <td><small>${App.sanitizeHTML(r.notes || '-')}</small></td>
                                <td><small>${r.processed_by_username || 'System'}</small></td>
                            </tr>
                        `).join('');
                        
                        adminRefundsSection = `
                            <div class="card mt-4">
                                <div class="card-header bg-warning"><h5><i class="bi bi-shield-lock"></i> Admin: Refund Management & Adjustments</h5></div>
                                <div class="mb-3 p-3">
                                    <div class="row g-2">
                                        <div class="col-md-4">
                                            <input type="text" class="form-control form-control-sm" id="refund-search" placeholder="Search property, type, or notes...">
                                        </div>
                                        <div class="col-md-2">
                                            <select class="form-select form-select-sm" id="refund-disposition-filter">
                                                <option value="">All Dispositions</option>
                                                ${this.getLookupOptions('bond_disposition').map(o => `<option value="${o.lookup_key}">${o.label}</option>`).join('')}
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <select class="form-select form-select-sm" id="refund-payment-type-filter">
                                                <option value="">All Payment Types</option>
                                                ${this.getLookupOptions('payment_type').map(o => `<option value="${o.lookup_key}">${o.label}</option>`).join('')}
                                            </select>
                                        </div>
                                        <div class="col-md-4 text-end">
                                            <button class="btn btn-sm btn-success" id="export-refunds-csv"><i class="bi bi-download"></i> Export CSV</button>
                                            <button class="btn btn-sm btn-info" id="print-refunds-pdf"><i class="bi bi-printer"></i> Print PDF</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-sm mb-0" id="refunds-table">
                                        <thead class="table-light">
                                            <tr>
                                                <th scope="col" style="cursor:pointer;" class="sortable" data-sort="refund_date">Date <i class="bi bi-arrow-down-up"></i></th>
                                                <th scope="col" style="cursor:pointer;" class="sortable" data-sort="property">Property <i class="bi bi-arrow-down-up"></i></th>
                                                <th scope="col" style="cursor:pointer;" class="sortable" data-sort="payment_type">Payment Type <i class="bi bi-arrow-down-up"></i></th>
                                                <th scope="col" class="text-end" style="cursor:pointer;" class="sortable" data-sort="original_amount">Original Amount <i class="bi bi-arrow-down-up"></i></th>
                                                <th scope="col" class="text-end" style="cursor:pointer;" class="sortable" data-sort="refund_amount">Refund Amount <i class="bi bi-arrow-down-up"></i></th>
                                                <th scope="col">Disposition</th>
                                                <th scope="col">Notes</th>
                                                <th scope="col">Processed By</th>
                                            </tr>
                                        </thead>
                                        <tbody>${refundRows}</tbody>
                                    </table>
                                </div>
                                <div class="card-footer text-muted small"><i class="bi bi-info-circle"></i> Click on "Refunded" or "Forfeited" badge to edit refund disposition and amount.</div>
                            </div>
                        `;
                    }
                }

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3"><h1 class="h3 mb-0">Construction Bond Refunds</h1></div>
                    <div class="card mb-4">
                        <div class="card-header"><h5>Active Bonds for Refund</h5></div>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">First Payment</th>
                                        <th scope="col">Property</th>
                                        <th scope="col">Bond Type</th>
                                        <th scope="col" class="text-end">Total Paid</th>
                                        <th scope="col" class="text-end">Admin Fee</th>
                                        <th scope="col" class="text-end">Total Refunded</th>
                                        <th scope="col" class="text-end">Refundable Balance</th>
                                        <th scope="col">Action</th>
                                    </tr>
                                </thead>
                                <tbody>${activeBondRows}</tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card">
                        <div class="card-header"><h5>Completed Refund History</h5></div>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th scope="col">First Payment</th>
                                        <th scope="col">Property</th>
                                        <th scope="col">Bond Type</th>
                                        <th scope="col" class="text-end">Total Paid</th>
                                        <th scope="col" class="text-end">Admin Fee</th>
                                        <th scope="col" class="text-end">Total Refunded</th>
                                        <th scope="col">Disposition</th>
                                    </tr>
                                </thead>
                                <tbody>${completedBondRows}</tbody>
                            </table>
                        </div>
                    </div>
                    <div id="refunds-ai-panel"></div>
                    ${adminRefundsSection}`;

                // AI Insights
                // @ts-ignore
                try { const _rf = document.getElementById('refunds-ai-panel'); if (_rf && window.HOAInsights) _rf.innerHTML = HOAInsights.refunds(activeBonds, completedBonds) || ''; } catch(e) { console.warn('AI Refunds:', e); }

                // Store refund data for filtering and exporting
                this.refundsData = allRefundsData;
                
                // Setup event listeners for search, filter, sort, and export
                this.setupRefundsControls();

                if (!document.getElementById('refund-modal')) {
                    document.getElementById('modal-container').innerHTML += `
                        <div class="modal fade" id="refund-modal" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header"><h5 class="modal-title">Process Refund</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                                    <form id="refund-form">
                                        <div class="modal-body">
                                            <input type="hidden" name="property_id">
                                            <input type="hidden" name="primary_payment_id">
                                            <div id="refund-admin-fee-info"></div>
                                            <div class="mb-3">
                                                <label class="form-label">Refund Amount</label>
                                                <div class="input-group">
                                                    <span class="input-group-text">&#8369;</span>
                                                    <input type="text" class="form-control" name="refund_amount" readonly>
                                                </div>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Notes (Optional)</label>
                                                <textarea class="form-control" name="notes"></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                            <button type="submit" class="btn btn-primary">Submit Refund</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                        <div class="modal fade" id="edit-refund-modal" tabindex="-1">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header"><h5 class="modal-title">Edit Refund Disposition</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                                    <form id="edit-refund-form">
                                        <div class="modal-body">
                                            <input type="hidden" name="refund_id">
                                            <div class="mb-3">
                                                <label class="form-label">Refund Type <span class="text-danger">*</span></label>
                                                <select class="form-select" name="type" required>
                                                    ${this.buildLookupOptionsHTML('bond_disposition')}
                                                </select>
                                                <small class="text-muted">Change the disposition of this bond: was it refunded to the owner or forfeited due to violation?</small>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Refund Amount (?) <span class="text-danger">*</span></label>
                                                <input type="number" step="0.01" class="form-control" name="refund_amount" required min="0">
                                                <small class="text-muted">Adjust the actual refund amount. For forfeited bonds, this is typically 0 or the processing fee amount.</small>
                                            </div>
                                            <div class="mb-3">
                                                <label class="form-label">Notes / Reason</label>
                                                <textarea class="form-control" name="notes" rows="3" placeholder="e.g., Forfeited due to violation of construction rules"></textarea>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-warning">Update Refund</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>`;
                }
            };

App.setupRefundsControls = function () {
                const searchInput = document.getElementById('refund-search');
                const dispositionFilter = document.getElementById('refund-disposition-filter');
                const paymentTypeFilter = document.getElementById('refund-payment-type-filter');
                const exportBtn = document.getElementById('export-refunds-csv');
                const printBtn = document.getElementById('print-refunds-pdf');
                const sortableHeaders = document.querySelectorAll('.sortable');
                
                if (!searchInput || !this.refundsData) return;
                
                let sortField = 'refund_date';
                let sortDir = 'desc';
                
                const applyFilters = () => {
                    // @ts-ignore
                    const searchTerm = searchInput.value.toLowerCase();
                    // @ts-ignore
                    const dispositionVal = dispositionFilter.value;
                    // @ts-ignore
                    const paymentTypeVal = paymentTypeFilter.value;
                    const tbody = document.querySelector('#refunds-table tbody');
                    
                    const filtered = this.refundsData.filter(r => {
                        const matchesSearch = !searchTerm || 
                            `${r.block} ${r.lot} ${r.first_name} ${r.last_name} ${r.payment_type} ${r.notes}`.toLowerCase().includes(searchTerm);
                        const matchesDisposition = !dispositionVal || r.type === dispositionVal;
                        const matchesPaymentType = !paymentTypeVal || r.payment_type === paymentTypeVal;
                        return matchesSearch && matchesDisposition && matchesPaymentType;
                    });
                    
                    // Sort filtered data
                    filtered.sort((a, b) => {
                        let aVal = a[sortField] || '';
                        let bVal = b[sortField] || '';
                        if (sortField.includes('amount')) {
                            aVal = parseFloat(aVal) || 0;
                            bVal = parseFloat(bVal) || 0;
                        }
                        const comparison = aVal < bVal ? -1 : aVal > bVal ? 1 : 0;
                        return sortDir === 'asc' ? comparison : -comparison;
                    });
                    
                    // Rebuild table rows
                    tbody.innerHTML = filtered.map(r => `
                        <tr>
                            <td>${r.refund_date}</td>
                            <td>${this.formatBlockLot(r.block, r.lot)}<br><small>${r.first_name} ${r.last_name}</small></td>
                            <td>${r.payment_type}</td>
                            <td class="text-end">${this.formatCurrency(r.original_amount)}</td>
                            <td class="text-end">${this.formatCurrency(r.refund_amount)}</td>
                            <td>
                                <span class="badge bg-${this.getLookupBadgeColor('bond_disposition', r.type)} edit-refund-badge" style="cursor: pointer;" data-refund-id="${r.id}">
                                    ${this.getLookupLabel('bond_disposition', r.type)}
                                </span>
                            </td>
                            <td><small>${App.sanitizeHTML(r.notes || '-')}</small></td>
                            <td><small>${r.processed_by_username || 'System'}</small></td>
                        </tr>
                    `).join('') || `<tr><td colspan="8" class="text-center p-4">No refunds match your filters.</td></tr>`;
                };
                
                // Event listeners
                if (searchInput) searchInput.addEventListener('input', applyFilters);
                if (dispositionFilter) dispositionFilter.addEventListener('change', applyFilters);
                if (paymentTypeFilter) paymentTypeFilter.addEventListener('change', applyFilters);
                
                sortableHeaders.forEach(header => {
                    header.addEventListener('click', () => {
                        // @ts-ignore
                        const field = header.dataset.sort;
                        if (sortField === field) {
                            sortDir = sortDir === 'asc' ? 'desc' : 'asc';
                        } else {
                            sortField = field;
                            sortDir = 'asc';
                        }
                        applyFilters();
                    });
                });
                
                // Export to CSV
                if (exportBtn) {
                    exportBtn.addEventListener('click', () => {
                        // @ts-ignore
                        const searchTerm = searchInput.value.toLowerCase();
                        // @ts-ignore
                        const dispositionVal = dispositionFilter.value;
                        // @ts-ignore
                        const paymentTypeVal = paymentTypeFilter.value;
                        
                        const filtered = this.refundsData.filter(r => {
                            const matchesSearch = !searchTerm || 
                                `${r.block} ${r.lot} ${r.first_name} ${r.last_name} ${r.payment_type} ${r.notes}`.toLowerCase().includes(searchTerm);
                            const matchesDisposition = !dispositionVal || r.type === dispositionVal;
                            const matchesPaymentType = !paymentTypeVal || r.payment_type === paymentTypeVal;
                            return matchesSearch && matchesDisposition && matchesPaymentType;
                        });
                        
                        let csv = 'Date,Property,Block,Lot,Owner,Payment Type,Original Amount,Refund Amount,Disposition,Notes,Processed By\n';
                        filtered.forEach(r => {
                            csv += `"${r.refund_date}","${this.formatBlockLot(r.block, r.lot)}","${r.block}","${r.lot}","${this.csvCell(`${r.first_name} ${r.last_name}`)}","${r.payment_type}",${r.original_amount},${r.refund_amount},"${this.getLookupLabel('bond_disposition', r.type)}","${this.csvCell(r.notes || '')}","${r.processed_by_username || 'System'}"\n`;
                        });
                        
                        const blob = new Blob([csv], { type: 'text/csv' });
                        const url = window.URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = `refunds_${new Date().toISOString().split('T')[0]}.csv`;
                        a.click();
                    });
                }
                
                // Export to PDF
                if (printBtn) {
                    printBtn.addEventListener('click', () => {
                        this.generateRefundsPDF();
                    });
                }
            };

App.generateRefundsPDF = function () {
                // @ts-ignore
                const searchTerm = document.getElementById('refund-search')?.value.toLowerCase() || '';
                // @ts-ignore
                const dispositionVal = document.getElementById('refund-disposition-filter')?.value || '';
                // @ts-ignore
                const paymentTypeVal = document.getElementById('refund-payment-type-filter')?.value || '';
                
                const filtered = this.refundsData.filter(r => {
                    const matchesSearch = !searchTerm || 
                        `${r.block} ${r.lot} ${r.first_name} ${r.last_name} ${r.payment_type} ${r.notes}`.toLowerCase().includes(searchTerm);
                    const matchesDisposition = !dispositionVal || r.type === dispositionVal;
                    const matchesPaymentType = !paymentTypeVal || r.payment_type === paymentTypeVal;
                    return matchesSearch && matchesDisposition && matchesPaymentType;
                });
                
                // Open PDF generation endpoint
                const params = new URLSearchParams({
                    action: 'generate_refunds_pdf',
                    data: JSON.stringify(filtered)
                });
                window.open(`${this.apiBaseUrl}?${params.toString()}`, '_blank');
            };
