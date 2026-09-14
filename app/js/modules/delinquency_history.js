// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Point-in-time standing snapshots and per-property history modal.
 */
App.renderDelinquencyHistoryPage = async function (container) {
                if (!this.hasAccess('reports')) return this.renderAccessDenied(container);

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 flex-wrap gap-2">
                        <h1 class="h3 mb-0"><i class="bi bi-clock-history me-2"></i>Delinquency History</h1>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <input type="date" class="form-control form-control-sm" id="dh-date-picker" style="width:auto" value="${new Date().toISOString().slice(0,10)}">
                            <select class="form-select form-select-sm" id="dh-standing-filter" style="width:auto">
                                <option value="all" selected>All Standings</option>
                                <option value="delinquent">Delinquent</option>
                                <option value="good_standing">Good Standing</option>
                                <option value="on_terms">On Terms</option>
                                <option value="na">N/A</option>
                            </select>
                            <button class="btn btn-primary btn-sm" id="dh-load-btn"><i class="bi bi-search me-1"></i>View Standing</button>
                        </div>
                    </div>
                    <p class="text-muted small mb-3"><i class="bi bi-info-circle me-1"></i>Pick any date to see each property's standing as of that day — calculated from actual arrears and payment records.</p>
                    <div class="row g-3 mb-3" id="dh-summary-cards"></div>
                    <div class="card shadow-sm mb-3" id="dh-trend-card">
                        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span class="fw-semibold"><i class="bi bi-graph-up me-2"></i>Standing Trend</span>
                            <div class="d-flex gap-3 align-items-center flex-wrap" id="dh-chart-toggles">
                                <select class="form-select form-select-sm" id="dh-chart-months" style="width:auto">
                                    <option value="6">Last 6 months</option>
                                    <option value="12" selected>Last 12 months</option>
                                    <option value="24">Last 24 months</option>
                                </select>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="checkbox" id="dh-show-delinquent" checked>
                                    <label class="form-check-label small text-danger fw-semibold" for="dh-show-delinquent">Delinquent</label>
                                </div>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="checkbox" id="dh-show-good" checked>
                                    <label class="form-check-label small text-success fw-semibold" for="dh-show-good">Good Standing</label>
                                </div>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="checkbox" id="dh-show-terms">
                                    <label class="form-check-label small text-warning fw-semibold" for="dh-show-terms">On Terms</label>
                                </div>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="checkbox" id="dh-show-billable">
                                    <label class="form-check-label small text-info fw-semibold" for="dh-show-billable">Billable Total</label>
                                </div>
                            </div>
                        </div>
                        <div class="card-body py-2">
                            <div style="position:relative;height:280px">
                                <canvas id="dh-trend-chart"></canvas>
                            </div>
                        </div>
                    </div>
                    <div class="card shadow-sm">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <span id="dh-table-title" class="fw-semibold">Loading...</span>
                            <div class="d-flex gap-2">
                                <button class="btn btn-sm btn-outline-secondary d-none" id="dh-export-csv-btn"><i class="bi bi-filetype-csv me-1"></i>CSV</button>
                                <button class="btn btn-sm btn-outline-danger d-none" id="dh-export-pdf-btn"><i class="bi bi-file-pdf me-1"></i>PDF</button>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-sm table-hover mb-0" id="dh-table">
                                    <thead class="table-light">
                                        <tr>
                                            <th scope="col">#</th>
                                            <th scope="col">Block/Lot</th>
                                            <th scope="col">Homeowner</th>
                                            <th scope="col" class="text-center">Unpaid Months</th>
                                            <th scope="col" class="text-end">Total Arrears</th>
                                            <th scope="col" class="text-center">Standing</th>
                                            <th scope="col" class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dh-tbody">
                                        <tr><td colspan="7" class="text-center py-4"><div class="spinner-border spinner-border-sm"></div> Calculating standing...</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>`;

                // G2: unified standing pill (replaces local enum map).
                const standingBadge = (s) => App.renderStandingPill(s);

                let currentData = [];

                const loadStanding = async () => {
                    // @ts-ignore
                    const date = document.getElementById('dh-date-picker').value;
                    // @ts-ignore
                    const filter = document.getElementById('dh-standing-filter').value;
                    if (!date) { this.showNotification('Please select a date.', 'warning'); return; }

                    const tbody = document.getElementById('dh-tbody');
                    tbody.innerHTML = '<tr><td colspan="7" class="text-center py-4"><div class="spinner-border spinner-border-sm"></div> Calculating standing as of ' + date + '...</td></tr>';

                    const res = await this.api('get_delinquency_snapshot', { date }, 'GET');
                    if (!res || !res.data) { tbody.innerHTML = '<tr><td colspan="7" class="text-center text-muted py-4">Could not calculate standing for this date.</td></tr>'; return; }

                    const summary = res.summary || {};
                    const dateLabel = new Date(date + 'T00:00:00').toLocaleDateString('en-PH', {weekday:'long', year:'numeric', month:'long', day:'numeric'});

                    document.getElementById('dh-summary-cards').innerHTML = `
                        <div class="col-6 col-md-3"><div class="card text-center"><div class="card-body py-2"><div class="text-muted small">Total</div><div class="h4 mb-0">${summary.total || 0}</div></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center border-danger"><div class="card-body py-2"><div class="text-danger small">Delinquent</div><div class="h4 mb-0 text-danger">${summary.delinquent || 0}</div></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center border-success"><div class="card-body py-2"><div class="text-success small">Good Standing</div><div class="h4 mb-0 text-success">${summary.good_standing || 0}</div></div></div></div>
                        <div class="col-6 col-md-3"><div class="card text-center border-warning"><div class="card-body py-2"><div class="text-warning small">On Terms</div><div class="h4 mb-0 text-warning">${summary.on_terms || 0}</div></div></div></div>
                    `;

                    let data = res.data;
                    if (filter !== 'all') data = data.filter(r => r.standing === filter);
                    currentData = data;

                    const standingLabels = { delinquent: 'Delinquent', good_standing: 'Good Standing', on_terms: 'On Terms', na: 'N/A', all: 'All Properties' };
                    document.getElementById('dh-table-title').textContent = `${standingLabels[filter] || 'All'} \u2014 ${dateLabel} (${data.length} properties)`;

                    document.getElementById('dh-export-csv-btn').classList.toggle('d-none', !data.length);
                    document.getElementById('dh-export-pdf-btn').classList.toggle('d-none', !data.length);

                    if (!data.length) {
                        tbody.innerHTML = `<tr><td colspan="7" class="text-center text-muted py-4">No ${filter === 'all' ? '' : standingLabels[filter]?.toLowerCase() + ' '}properties found as of this date.</td></tr>`;
                        return;
                    }

                    tbody.innerHTML = data.map((r, i) => `<tr>
                        <td>${i + 1}</td>
                        <td>Blk ${r.block} Lot ${r.lot}</td>
                        <td>${this.sanitizeHTML(r.owner_name)}</td>
                        <td class="text-center">${r.unpaid_months}</td>
                        <td class="text-end">\u20B1${Number(r.total_arrears).toLocaleString('en-PH', {minimumFractionDigits:2})}</td>
                        <td class="text-center">${standingBadge(r.standing)}</td>
                        <td class="text-center">
                            <button class="btn btn-sm btn-outline-primary dh-history-btn" data-id="${r.property_id}" data-label="Blk ${r.block} Lot ${r.lot}" title="View standing history"><i class="bi bi-graph-up"></i></button>
                            <a href="#/property/${r.property_id}" class="btn btn-sm btn-outline-secondary" title="View property"><i class="bi bi-eye"></i></a>
                        </td>
                    </tr>`).join('');

                    tbody.querySelectorAll('.dh-history-btn').forEach(btn => {
                        // @ts-ignore
                        btn.addEventListener('click', () => this._showPropertyStandingHistory(btn.dataset.id, btn.dataset.label));
                    });
                };

                document.getElementById('dh-load-btn').addEventListener('click', loadStanding);
                document.getElementById('dh-standing-filter').addEventListener('change', loadStanding);
                document.getElementById('dh-date-picker').addEventListener('change', loadStanding);

                document.getElementById('dh-export-csv-btn').addEventListener('click', () => {
                    if (!currentData.length) return;
                    // @ts-ignore
                    const date = document.getElementById('dh-date-picker').value;
                    const headers = ['#','Block','Lot','Homeowner','Unpaid Months','Total Arrears','Standing'];
                    const standingLabels = { delinquent: 'Delinquent', good_standing: 'Good Standing', on_terms: 'On Terms', na: 'N/A' };
                    const rows = currentData.map((r, i) => [i+1, r.block, r.lot, `"${r.owner_name}"`, r.unpaid_months, r.total_arrears, standingLabels[r.standing] || r.standing]);
                    const csv = [headers.join(','), ...rows.map(r => r.join(','))].join('\n');
                    const blob = new Blob([csv], { type: 'text/csv' });
                    const a = document.createElement('a');
                    a.href = URL.createObjectURL(blob);
                    a.download = `Standing_AsOf_${date}.csv`;
                    a.click();
                });

                document.getElementById('dh-export-pdf-btn').addEventListener('click', () => {
                    // @ts-ignore
                    const date = document.getElementById('dh-date-picker').value;
                    // @ts-ignore
                    const standing = document.getElementById('dh-standing-filter').value;
                    window.open(`php/api.php?action=print_delinquency_snapshot_pdf&date=${date}&standing=${standing}`, '_blank');
                });

                // Auto-load today's standing + trend chart in parallel
                let dhTrendChart = null;
                let dhTrendData = null;

                const buildTrendChart = () => {
                    if (!dhTrendData || !dhTrendData.length) return;
                    const canvas = document.getElementById('dh-trend-chart');
                    if (!canvas) return;
                    if (dhTrendChart) { dhTrendChart.destroy(); dhTrendChart = null; }

                    const labels = dhTrendData.map(d => d.label);
                    const datasets = [];

                    // @ts-ignore
                    if (document.getElementById('dh-show-delinquent').checked) {
                        datasets.push({
                            label: 'Delinquent',
                            data: dhTrendData.map(d => d.delinquent),
                            borderColor: '#dc3545',
                            backgroundColor: 'rgba(220,53,69,0.1)',
                            fill: true,
                            tension: 0.3,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            borderWidth: 2,
                        });
                    }
                    // @ts-ignore
                    if (document.getElementById('dh-show-good').checked) {
                        datasets.push({
                            label: 'Good Standing',
                            data: dhTrendData.map(d => d.good_standing),
                            borderColor: '#198754',
                            backgroundColor: 'rgba(25,135,84,0.1)',
                            fill: true,
                            tension: 0.3,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            borderWidth: 2,
                        });
                    }
                    // @ts-ignore
                    if (document.getElementById('dh-show-terms').checked) {
                        datasets.push({
                            label: 'On Terms',
                            data: dhTrendData.map(d => d.on_terms),
                            borderColor: '#ffc107',
                            backgroundColor: 'rgba(255,193,7,0.1)',
                            fill: true,
                            tension: 0.3,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            borderWidth: 2,
                        });
                    }
                    // @ts-ignore
                    if (document.getElementById('dh-show-billable').checked) {
                        datasets.push({
                            label: 'Billable Total',
                            data: dhTrendData.map(d => d.billable),
                            borderColor: '#0dcaf0',
                            backgroundColor: 'transparent',
                            fill: false,
                            tension: 0.3,
                            pointRadius: 3,
                            pointHoverRadius: 5,
                            borderWidth: 2,
                            borderDash: [5, 5],
                        });
                    }

                    // @ts-ignore
                    dhTrendChart = new Chart(canvas.getContext('2d'), {
                        type: 'line',
                        data: { labels, datasets },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: { mode: 'index', intersect: false },
                            plugins: {
                                legend: { display: false },
                                tooltip: {
                                    callbacks: {
                                        afterBody: (items) => {
                                            const idx = items[0]?.dataIndex;
                                            if (idx === undefined || !dhTrendData[idx]) return '';
                                            const d = dhTrendData[idx];
                                            return `\nBillable: ${d.billable}  |  Delinquent + Good + On Terms = ${d.delinquent + d.good_standing + d.on_terms}`;
                                        }
                                    }
                                }
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: { precision: 0 },
                                    title: { display: true, text: 'Properties' }
                                },
                                x: {
                                    title: { display: true, text: 'Month' }
                                }
                            }
                        }
                    });
                };

                const loadTrendData = async (months) => {
                    const res = await this.api('get_standing_trend', { months }, 'GET');
                    if (res?.data) {
                        dhTrendData = res.data;
                        buildTrendChart();
                    }
                };

                // Toggle handlers
                document.querySelectorAll('#dh-chart-toggles input[type="checkbox"]').forEach(cb => {
                    cb.addEventListener('change', buildTrendChart);
                });
                document.getElementById('dh-chart-months').addEventListener('change', (e) => {
                    // @ts-ignore
                    loadTrendData(parseInt(e.target.value));
                });

                // Load both in parallel
                await Promise.all([loadStanding(), loadTrendData(12)]);
};

App._showPropertyStandingHistory = async function (propertyId, label) {
                const res = await this.api('get_property_standing_history', { property_id: propertyId }, 'GET');
                const history = res?.data || [];
                // G2: unified standing pill (replaces local enum map; previously had on_terms→warning bug).
                const standingBadge = (s) => App.renderStandingPill(s);

                this.renderModal({
                    id: 'dh-history-modal',
                    title: `Standing History \u2014 ${this.sanitizeHTML(label)}`,
                    size: 'lg',
                    body: !history.length
                        ? '<div class="text-center text-muted py-4"><i class="bi bi-clock" style="font-size:2rem;opacity:0.3"></i><p class="mt-2">No standing history recorded yet.</p></div>'
                        : `<div class="table-responsive"><table class="table table-sm">
                            <thead><tr><th scope="col">Date</th><th scope="col" class="text-center">Standing</th><th scope="col" class="text-center">Unpaid Months</th><th scope="col" class="text-end">Total Arrears</th><th scope="col" class="text-center">Membership</th><th scope="col" class="text-center">Payment Terms</th></tr></thead>
                            <tbody>${history.map(h => {
                                // Detect changes: highlight rows where standing changed from previous
                                return `<tr>
                                    <td>${new Date(h.snapshot_date + 'T00:00:00').toLocaleDateString('en-PH', {year:'numeric', month:'short', day:'numeric'})}</td>
                                    <td class="text-center">${standingBadge(h.standing)}</td>
                                    <td class="text-center">${h.unpaid_months}</td>
                                    <td class="text-end">\u20B1${Number(h.total_arrears).toLocaleString('en-PH', {minimumFractionDigits:2})}</td>
                                    <td class="text-center">${Number(h.membership_fee_paid) === 1 ? '<i class="bi bi-check-circle text-success"></i>' : '<i class="bi bi-x-circle text-danger"></i>'}</td>
                                    <td class="text-center">${Number(h.has_payment_terms) === 1 ? '<i class="bi bi-check-circle text-info"></i>' : '\u2014'}</td>
                                </tr>`;
                            }).join('')}</tbody></table></div>`,
                    footer: '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>'
                });
            };
