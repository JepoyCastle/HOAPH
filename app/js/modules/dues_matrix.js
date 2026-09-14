// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Year-at-a-glance dues / arrears matrix.
 */
App.renderDuesMatrixPage = async function (container) {
                if (!this.isModuleEnabled('dues_matrix')) return this.renderModuleDisabled(container, 'dues_matrix');
                if (!this.hasAccess('payments') && !this.hasAccess('reports') && !this.hasAccess('collection-tracking') && !this.hasAccess('dues_matrix'))
                    return this.renderAccessDenied(container);

                const currentYear = new Date().getFullYear();
                // @ts-ignore
                const st = this.duesMatrixState;

                container.innerHTML = this.createPageHeader('Monthly Dues Matrix', [`<a href="resources/billing-payments-guide.html#dues-matrix" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info" title="View Guide"><i class="bi bi-question-circle"></i></a>`], 'Year-at-a-glance view of arrears and payment status per property') +
                `<div id="dues_matrix-module-guide"></div>
                <div class="card mb-3">
                    <div class="card-bd p-3">
                        <div class="row g-2 align-items-end">
                            <div class="col-auto">
                                <label class="form-label mb-1 small fw-semibold">Year</label>
                                <select id="dm-year" class="form-select form-select-sm" style="width:120px">
                                    <option value="${currentYear}">${currentYear}</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <label class="form-label mb-1 small fw-semibold">Block</label>
                                <select id="dm-block" class="form-select form-select-sm" style="width:120px">
                                    <option value="">All Blocks</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <label class="form-label mb-1 small fw-semibold">Status Filter</label>
                                <select id="dm-status" class="form-select form-select-sm" style="width:150px">
                                    <option value="">All</option>
                                    <option value="has_unpaid">Has Unpaid</option>
                                    <option value="all_paid">Fully Paid</option>
                                    <option value="has_partial">Has Partial</option>
                                    <option value="has_advance">Has Advance Credit</option>
                                </select>
                            </div>
                            <div class="col-auto">
                                <label class="form-label mb-1 small fw-semibold">Search</label>
                                <input type="text" id="dm-search" class="form-control form-control-sm" placeholder="Owner name or lot..." style="width:180px">
                            </div>
                            <div class="col-auto d-flex align-items-end pb-1">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="dm-hide-nonbillable" checked>
                                    <label class="form-check-label small" for="dm-hide-nonbillable">Hide non-billable</label>
                                </div>
                            </div>
                            <div class="col-auto">
                                <button class="btn btn-sm btn-primary" id="dm-load-btn"><i class="bi bi-arrow-clockwise me-1"></i>Load</button>
                            </div>
                            <div class="col-auto ms-auto">
                                <button class="btn btn-sm btn-outline-secondary" id="dm-export-btn" disabled><i class="bi bi-download me-1"></i>Export CSV</button>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- Summary cards -->
                <div class="row g-2 mb-3" id="dm-summary" style="display:none">
                    <div class="col-md-3"><div class="card text-center p-2"><div class="small text-muted">Total Charged</div><div class="fw-bold fs-5" id="dm-s-charged">-</div></div></div>
                    <div class="col-md-3"><div class="card text-center p-2"><div class="small text-muted">Total Collected</div><div class="fw-bold fs-5 text-success" id="dm-s-paid">-</div></div></div>
                    <div class="col-md-3"><div class="card text-center p-2"><div class="small text-muted">Outstanding</div><div class="fw-bold fs-5 text-danger" id="dm-s-outstanding">-</div></div></div>
                    <div class="col-md-3"><div class="card text-center p-2"><div class="small text-muted">Collection Rate</div><div class="fw-bold fs-5" id="dm-s-rate">-</div></div></div>
                </div>
                <!-- Legend -->
                <div class="mb-2 d-flex flex-wrap gap-3 small" id="dm-legend" style="display:none">
                    <span><span class="badge" style="background:#28a745">&nbsp;&nbsp;</span> Paid</span>
                    <span><span class="badge" style="background:#ffc107">&nbsp;&nbsp;</span> Partial</span>
                    <span><span class="badge" style="background:#dc3545">&nbsp;&nbsp;</span> Unpaid</span>
                    <span><span class="badge" style="background:#6c757d">&nbsp;&nbsp;</span> Voided/Waived</span>
                    <span><span class="badge" style="background:#e9ecef;border:1px solid #dee2e6">&nbsp;&nbsp;</span> No Charge</span>
                </div>
                <!-- Matrix table -->
                <div class="card">
                    <div class="card-bd p-0" id="dm-table-wrap">
                        <div class="text-center py-5 text-muted">Select year and click <strong>Load</strong> to view the dues matrix.</div>
                    </div>
                </div>`;
                this.renderModuleGuide('dues_matrix', 'dues_matrix-module-guide');

                // Load data immediately
                await this._dmLoad();

                // Wire events
                document.getElementById('dm-load-btn')?.addEventListener('click', () => this._dmLoad());
                document.getElementById('dm-year')?.addEventListener('change', () => this._dmLoad());
                document.getElementById('dm-block')?.addEventListener('change', () => this._dmLoad());
                document.getElementById('dm-status')?.addEventListener('change', () => this._dmRenderFiltered());
                document.getElementById('dm-search')?.addEventListener('input', () => this._dmRenderFiltered());
                document.getElementById('dm-hide-nonbillable')?.addEventListener('change', () => this._dmRenderFiltered());
                document.getElementById('dm-export-btn')?.addEventListener('click', () => this._dmExportCSV());
            };

App._dmLoad = async function () {
                const st = this.duesMatrixState;
                // @ts-ignore
                st.year  = parseInt(document.getElementById('dm-year')?.value) || new Date().getFullYear();
                // @ts-ignore
                st.block = document.getElementById('dm-block')?.value || '';

                const wrap = document.getElementById('dm-table-wrap');
                if (wrap) wrap.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-primary"></div></div>';

                const params = { year: st.year };
                if (st.block) params.block = st.block;

                const res = await this.api('get_dues_matrix', params, 'GET');
                if (!res || res.status !== 'success') {
                    if (wrap) wrap.innerHTML = '<div class="text-center py-4 text-danger">Failed to load matrix data.</div>';
                    return;
                }

                st.data = res.data;

                // Populate year dropdown
                const yearSel = document.getElementById('dm-year');
                if (yearSel && res.data.years?.length) {
                    const curVal = st.year;
                    yearSel.innerHTML = res.data.years.map(y => `<option value="${y}" ${parseInt(y)===curVal?'selected':''}>${y}</option>`).join('');
                }

                // Populate block dropdown
                const blockSel = document.getElementById('dm-block');
                if (blockSel && res.data.blocks?.length) {
                    const curBlock = st.block;
                    // `block` is an int column — the API returns these as JSON numbers,
                    // while curBlock (read from the <select>'s .value) is always a string.
                    // A strict b===curBlock never matched, so no <option> ever got marked
                    // selected and the browser fell back to the first one ("All Blocks")
                    // every time this list was rebuilt.
                    blockSel.innerHTML = '<option value="">All Blocks</option>' +
                        res.data.blocks.map(b => `<option value="${this.sanitizeHTML(b)}" ${String(b)===String(curBlock)?'selected':''}>${this.sanitizeHTML(b)}</option>`).join('');
                }

                // Update summary
                const s = res.data.summary;
                document.getElementById('dm-summary').style.display = '';
                document.getElementById('dm-legend').style.display = '';
                document.getElementById('dm-s-charged').textContent = this.formatCurrency(s.charged);
                document.getElementById('dm-s-paid').textContent = this.formatCurrency(s.paid);
                document.getElementById('dm-s-outstanding').textContent = this.formatCurrency(s.outstanding);
                const rate = s.charged > 0 ? ((s.paid / s.charged) * 100).toFixed(1) + '%' : '—';
                document.getElementById('dm-s-rate').textContent = rate;

                // @ts-ignore
                document.getElementById('dm-export-btn').disabled = false;

                this._dmRenderFiltered();

                // Refresh the onboarding guide in place — unlike other modules, this
                // page never re-renders itself after the initial load (no hideModalAndRefresh/
                // router() round-trip), so without this the guide stays frozen at its
                // pre-load state even after a year-view loads or a block gets picked.
                this.renderModuleGuide('dues_matrix', 'dues_matrix-module-guide');
            };

App._dmRenderFiltered = function () {
                const st = this.duesMatrixState;
                if (!st.data?.matrix) return;

                // @ts-ignore
                const statusFilter = document.getElementById('dm-status')?.value || '';
                // @ts-ignore
                const search = (document.getElementById('dm-search')?.value || '').toLowerCase().trim();
                // @ts-ignore
                const hideNonBillable = document.getElementById('dm-hide-nonbillable')?.checked ?? true;

                let rows = st.data.matrix;

                // Billable filter (default: hide non-billable)
                if (hideNonBillable) {
                    rows = rows.filter(r => r.is_billable);
                }

                // Status filter
                if (statusFilter === 'has_unpaid') {
                    rows = rows.filter(r => Object.values(r.months).some(m => m.status === 'unpaid'));
                } else if (statusFilter === 'all_paid') {
                    rows = rows.filter(r => {
                        const active = Object.values(r.months).filter(m => m.status !== 'none' && !['voided','waived','cancelled','writeoff'].includes(m.status));
                        return active.length > 0 && active.every(m => m.status === 'paid');
                    });
                } else if (statusFilter === 'has_partial') {
                    rows = rows.filter(r => Object.values(r.months).some(m => m.status === 'partial'));
                } else if (statusFilter === 'has_advance') {
                    rows = rows.filter(r => r.advance_credit > 0);
                }

                // Search filter
                if (search) {
                    rows = rows.filter(r =>
                        r.owner_name.toLowerCase().includes(search) ||
                        ('blk ' + r.block + ' lot ' + r.lot).toLowerCase().includes(search) ||
                        (r.block + '').includes(search) ||
                        (r.lot + '').includes(search)
                    );
                }

                this._dmRenderTable(rows, st.data.year, st.data.month_summary);

                // Recalculate summary from visible rows
                const charged = rows.reduce((a, r) => a + r.total_charged, 0);
                const paid = rows.reduce((a, r) => a + r.total_paid, 0);
                const outstanding = rows.reduce((a, r) => a + r.total_remaining, 0);
                document.getElementById('dm-s-charged').textContent = this.formatCurrency(charged);
                document.getElementById('dm-s-paid').textContent = this.formatCurrency(paid);
                document.getElementById('dm-s-outstanding').textContent = this.formatCurrency(outstanding);
                const rate = charged > 0 ? ((paid / charged) * 100).toFixed(1) + '%' : '—';
                document.getElementById('dm-s-rate').textContent = rate;
            };

App._dmRenderTable = function (rows, year, monthSummary) {
                const wrap = document.getElementById('dm-table-wrap');
                if (!wrap) return;

                const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

                if (!rows.length) {
                    wrap.innerHTML = '<div class="text-center py-4 text-muted">No properties match the current filters.</div>';
                    return;
                }

                const statusColor = (s) => {
                    switch(s) {
                        case 'paid': return 'background:#d4edda;color:#155724';
                        case 'partial': return 'background:#fff3cd;color:#856404';
                        case 'unpaid': return 'background:#f8d7da;color:#721c24';
                        case 'voided': case 'waived': case 'cancelled': case 'writeoff':
                            return 'background:#e2e3e5;color:#6c757d';
                        default: return 'background:#f8f9fa;color:#adb5bd';
                    }
                };

                const statusIcon = (s) => {
                    switch(s) {
                        case 'paid': return '✓';
                        case 'partial': return '◐';
                        case 'unpaid': return '✗';
                        case 'voided': case 'waived': case 'cancelled': case 'writeoff': return '—';
                        default: return '';
                    }
                };

                let html = `<div class="table-responsive" style="max-height:70vh;overflow:auto">
                <table class="table table-sm table-bordered mb-0" style="font-size:0.78rem;white-space:nowrap">
                <thead class="table-light" style="position:sticky;top:0;z-index:2">
                    <tr>
                        <th scope="col" style="position:sticky;left:0;z-index:3;background:#f8f9fa;min-width:60px">#</th>
                        <th scope="col" style="position:sticky;left:40px;z-index:3;background:#f8f9fa;min-width:80px">Block/Lot</th>
                        <th scope="col" style="position:sticky;left:130px;z-index:3;background:#f8f9fa;min-width:150px">Owner</th>
                        ${months.map(m => `<th scope="col" class="text-center" style="min-width:72px">${m} ${year}</th>`).join('')}
                        <th scope="col" class="text-end" style="min-width:90px">Charged</th>
                        <th scope="col" class="text-end" style="min-width:90px">Paid</th>
                        <th scope="col" class="text-end" style="min-width:90px">Balance</th>
                    </tr>
                </thead>
                <tbody>`;

                rows.forEach((r, idx) => {
                    const propUrl = `#/property/${r.property_id}`;
                    html += `<tr>
                        <td style="position:sticky;left:0;background:#fff" class="text-muted">${idx + 1}</td>
                        <td style="position:sticky;left:40px;background:#fff"><a href="${propUrl}" class="text-decoration-none fw-semibold">Blk ${this.sanitizeHTML(r.block)} Lot ${this.sanitizeHTML(r.lot)}</a></td>
                        <td style="position:sticky;left:130px;background:#fff" class="text-truncate" title="${this.sanitizeHTML(r.owner_name)}">${this.sanitizeHTML(r.owner_name)}</td>`;

                    for (let m = 1; m <= 12; m++) {
                        const cell = r.months[m];
                        const style = statusColor(cell.status);
                        let title = months[m-1] + ' ' + year + ': ' + (cell.status === 'none' ? 'No charge' : cell.status.charAt(0).toUpperCase() + cell.status.slice(1));
                        if (cell.amount > 0) {
                            title += `\nCharged: \u20B1${cell.amount.toLocaleString('en-PH', {minimumFractionDigits:2})}`;
                            title += `\nPaid: \u20B1${cell.paid.toLocaleString('en-PH', {minimumFractionDigits:2})}`;
                            if (cell.remaining > 0) title += `\nBalance: \u20B1${cell.remaining.toLocaleString('en-PH', {minimumFractionDigits:2})}`;
                        }
                        html += `<td class="text-center" style="${style};cursor:pointer;font-weight:600" title="${this.sanitizeHTML(title)}">${statusIcon(cell.status)}</td>`;
                    }

                    html += `<td class="text-end">${r.total_charged > 0 ? this.formatCurrency(r.total_charged) : '\u2014'}</td>
                        <td class="text-end text-success">${r.total_paid > 0 ? this.formatCurrency(r.total_paid) : '\u2014'}</td>
                        <td class="text-end ${r.total_remaining > 0 ? 'text-danger fw-bold' : ''}">${r.total_remaining > 0 ? this.formatCurrency(r.total_remaining) : (r.advance_credit > 0 ? '<span class="text-info" title="Advance credit">+' + this.formatCurrency(r.advance_credit) + '</span>' : '\u2014')}</td>
                    </tr>`;
                });

                // Summary footer
                if (monthSummary) {
                    html += `<tr class="table-light fw-bold" style="position:sticky;bottom:0;z-index:1">
                        <td style="position:sticky;left:0;background:#f8f9fa"></td>
                        <td style="position:sticky;left:40px;background:#f8f9fa" colspan="2">
                            Total (${rows.length} properties)
                        </td>`;
                    for (let m = 1; m <= 12; m++) {
                        const ms = monthSummary[m];
                        if (!ms) { html += '<td></td>'; continue; }
                        const total = ms.count_paid + ms.count_partial + ms.count_unpaid;
                        html += `<td class="text-center small" title="Paid: ${ms.count_paid} | Partial: ${ms.count_partial} | Unpaid: ${ms.count_unpaid}">
                            ${total > 0 ? `<span class="text-success">${ms.count_paid}</span>/<span class="text-warning">${ms.count_partial}</span>/<span class="text-danger">${ms.count_unpaid}</span>` : '—'}
                        </td>`;
                    }
                    const totC = rows.reduce((a,r) => a + r.total_charged, 0);
                    const totP = rows.reduce((a,r) => a + r.total_paid, 0);
                    const totR = rows.reduce((a,r) => a + r.total_remaining, 0);
                    html += `<td class="text-end">${this.formatCurrency(totC)}</td>
                        <td class="text-end text-success">${this.formatCurrency(totP)}</td>
                        <td class="text-end text-danger">${this.formatCurrency(totR)}</td>
                    </tr>`;
                }

                html += '</tbody></table></div>';

                // Property count badge
                html += `<div class="p-2 small text-muted">Showing ${rows.length} properties for ${year}</div>`;

                wrap.innerHTML = html;
            };

App._dmExportCSV = function () {
                const st = this.duesMatrixState;
                if (!st.data?.matrix?.length) return;

                const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
                const year = st.data.year;

                // Apply same filters as the visible table
                // @ts-ignore
                const statusFilter = document.getElementById('dm-status')?.value || '';
                // @ts-ignore
                const search = (document.getElementById('dm-search')?.value || '').toLowerCase().trim();
                // @ts-ignore
                const hideNonBillable = document.getElementById('dm-hide-nonbillable')?.checked ?? true;

                let exportRows = st.data.matrix;
                if (hideNonBillable) exportRows = exportRows.filter(r => r.is_billable);
                if (statusFilter === 'has_unpaid') exportRows = exportRows.filter(r => Object.values(r.months).some(m => m.status === 'unpaid'));
                else if (statusFilter === 'all_paid') exportRows = exportRows.filter(r => { const a = Object.values(r.months).filter(m => m.status !== 'none' && !['voided','waived','cancelled','writeoff'].includes(m.status)); return a.length > 0 && a.every(m => m.status === 'paid'); });
                else if (statusFilter === 'has_partial') exportRows = exportRows.filter(r => Object.values(r.months).some(m => m.status === 'partial'));
                else if (statusFilter === 'has_advance') exportRows = exportRows.filter(r => r.advance_credit > 0);
                if (search) exportRows = exportRows.filter(r => r.owner_name.toLowerCase().includes(search) || ('blk ' + r.block + ' lot ' + r.lot).toLowerCase().includes(search) || (r.block + '').includes(search) || (r.lot + '').includes(search));

                let csv = 'Block,Lot,Owner,Lot Area';
                for (let m = 1; m <= 12; m++) csv += `,${months[m-1]} ${year} Status,${months[m-1]} ${year} Amount,${months[m-1]} ${year} Paid,${months[m-1]} ${year} Balance`;
                csv += ',Total Charged,Total Paid,Total Balance,Advance Credit\n';

                for (const r of exportRows) {
                    csv += `"${r.block}","${r.lot}","${(r.owner_name||'').replace(/"/g,'""')}",${r.lot_area}`;
                    for (let m = 1; m <= 12; m++) {
                        const c = r.months[m];
                        csv += `,${c.status},${c.amount},${c.paid},${c.remaining}`;
                    }
                    csv += `,${r.total_charged},${r.total_paid},${r.total_remaining},${r.advance_credit}\n`;
                }

                const blob = new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url; a.download = `dues_matrix_${year}.csv`; a.click();
                URL.revokeObjectURL(url);
            };
