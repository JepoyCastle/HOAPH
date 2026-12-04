// Extracted from app.js on 2026-08-20. Do not re-merge.
/**
 * Good-standing print report and delinquency map.
 */
App.renderWeeklyReportsPage = async function (container) {
                if (!this.isModuleEnabled('weekly_reports')) return this.renderModuleDisabled(container, 'weekly_reports');
                if (!this.hasAccess('weekly_reports')) return this.renderAccessDenied(container);

                container.innerHTML = `
                    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3">
                        <div>
                            <h1 class="h3 mb-0"><i class="bi bi-journal-check me-2"></i>Weekly Reports</h1>
                            <small class="text-muted">Good Standing Report & Delinquency Map</small>
                        </div>
                        <div class="d-flex gap-2 align-items-center no-print">
                            <button class="btn btn-sm btn-primary" id="wr-tab-gs"><i class="bi bi-patch-check me-1"></i>Good Standing</button>
                            <button class="btn btn-sm btn-outline-secondary" id="wr-tab-map"><i class="bi bi-grid-3x3-gap me-1"></i>Delinquency Map</button>
                            <button class="btn btn-sm btn-outline-success" id="wr-refresh-btn" title="Refresh"><i class="bi bi-arrow-clockwise"></i></button>
                            <button class="btn btn-sm btn-outline-primary" id="wr-print-btn"><i class="bi bi-printer me-1"></i>Print</button>
                        </div>
                    </div>
                    <div id="wr-gs-panel"><div class="text-center py-5"><span class="spinner-border"></span><p class="mt-2">Loading report data...</p></div></div>
                    <div id="wr-map-panel" style="display:none"></div>`;

                // Tab switching
                const gsTab = container.querySelector('#wr-tab-gs');
                const mapTab = container.querySelector('#wr-tab-map');
                const gsPanel = container.querySelector('#wr-gs-panel');
                const mapPanel = container.querySelector('#wr-map-panel');

                const showTab = (tab) => {
                    const isGs = tab === 'gs';
                    gsPanel.style.display = isGs ? '' : 'none';
                    mapPanel.style.display = isGs ? 'none' : '';
                    gsTab.className = 'btn btn-sm ' + (isGs ? 'btn-primary' : 'btn-outline-secondary');
                    mapTab.className = 'btn btn-sm ' + (isGs ? 'btn-outline-secondary' : 'btn-primary');
                };
                gsTab.addEventListener('click', () => showTab('gs'));
                mapTab.addEventListener('click', () => showTab('map'));
                container.querySelector('#wr-print-btn').addEventListener('click', () => window.print());
                container.querySelector('#wr-refresh-btn').addEventListener('click', () => this.renderWeeklyReportsPage(container));

                // Fetch properties data
                const result = await this.api('get_properties', { standing: 'all', status: 'all' }, 'GET');
                if (!result || !result.data) {
                    gsPanel.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-exclamation-circle fs-3 d-block mb-2"></i>Could not load report data.</div>';
                    return;
                }

                const properties = result.data.map(p => ({
                    ...p,
                    standing_clean: (p.standing || 'N/A').startsWith('Delinquent') ? 'Delinquent' : ((p.standing || 'N/A').startsWith('On Terms') ? 'On Terms' : (p.standing || 'N/A')),
                    owner_name: `${p.first_name || ''} ${p.last_name || ''}`.trim() || 'N/A'
                }));

                this._renderGoodStandingReport(gsPanel, properties);
                this._renderDelinquencyMap(mapPanel, properties);
};

App._getWeekLabel = function () {
                const now = new Date();
                const day = now.getDay();
                const diff = day === 0 ? -6 : 1 - day;
                const mon = new Date(now); mon.setDate(now.getDate() + diff);
                const sun = new Date(mon); sun.setDate(mon.getDate() + 6);
                const o = { month: 'short', day: 'numeric' };
                // @ts-ignore
                return 'Week of ' + mon.toLocaleDateString('en-PH', o) + ' \u2014 ' + sun.toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' });
};

App._renderGoodStandingReport = function (panel, properties) {
                const good = properties.filter(p => p.standing_clean === 'Good Standing')
                    .sort((a, b) => {
                        const ba = parseInt(a.block) || 0, bb = parseInt(b.block) || 0;
                        return ba !== bb ? ba - bb : (parseInt(a.lot) || 0) - (parseInt(b.lot) || 0);
                    });

                const blocks = {}, blockOrder = [];
                good.forEach(r => {
                    if (!blocks[r.block]) { blocks[r.block] = []; blockOrder.push(r.block); }
                    blocks[r.block].push('Lot ' + r.lot);
                });
                blockOrder.sort((a, b) => (parseInt(a) || 0) - (parseInt(b) || 0));

                const weekLabel = this._getWeekLabel();
                const genAt = 'As of ' + new Date().toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' });
                const total = good.length;
                const logoUrl = (this._usableLogo ? this._usableLogo(this.settings.logo) : '') || '';

                if (blockOrder.length === 0) {
                    panel.innerHTML = '<div class="text-center text-muted py-5"><i class="bi bi-inbox display-5 d-block mb-2"></i>No good standing properties found.</div>';
                    return;
                }

                // Split into balanced pages
                let half = Math.ceil(total / 2), cum = 0, splitIdx = blockOrder.length;
                for (let i = 0; i < blockOrder.length; i++) {
                    cum += blocks[blockOrder[i]].length;
                    if (cum >= half) { splitIdx = i + 1; break; }
                }
                const page1Blocks = blockOrder.slice(0, splitIdx);
                const page2Blocks = blockOrder.slice(splitIdx);
                const totalPages = page2Blocks.length > 0 ? 2 : 1;

                const buildGrid = (list) => list.map(blk =>
                    `<div class="gs-block-section">
                        <div><span class="gs-block-title">BLOCK ${this.sanitizeHTML(String(blk))}</span><span class="gs-block-count">${blocks[blk].length} lot${blocks[blk].length === 1 ? '' : 's'}</span></div>
                        <div class="gs-divider"></div>
                        <div>${blocks[blk].map(l => `<span class="gs-lot-badge">${this.sanitizeHTML(l)}</span>`).join('')}</div>
                    </div>`
                ).join('');

                const buildPage = (list, num) => `
                    <div class="gs-page">
                        <div class="gs-page-header">
                            <div class="gs-page-num">Page ${num} of ${totalPages}</div>
                            <img src="${this.sanitizeHTML(logoUrl)}" alt="HOA Logo">
                            <p class="gs-subtitle">Good Standing Homeowners</p>
                            <div class="gs-week-pill">${weekLabel}</div>
                        </div>
                        <div class="gs-page-body">${buildGrid(list)}</div>
                        <div class="gs-page-footer">
                            <span class="gs-total"><i class="bi bi-patch-check-fill me-1"></i>${total} propert${total === 1 ? 'y' : 'ies'} in good standing</span>
                            <span class="gs-gen-at">${genAt}</span>
                        </div>
                    </div>`;

                let html = buildPage(page1Blocks, 1);
                if (page2Blocks.length) html += buildPage(page2Blocks, 2);
                panel.innerHTML = html;
};

App._renderDelinquencyMap = function (panel, properties) {
                const props = [...properties].sort((a, b) => {
                    const ba = parseInt(a.block) || 0, bb = parseInt(b.block) || 0;
                    return ba !== bb ? ba - bb : (parseInt(a.lot) || 0) - (parseInt(b.lot) || 0);
                });

                const blocks = {}, blockOrder = [];
                props.forEach(r => {
                    if (!blocks[r.block]) { blocks[r.block] = []; blockOrder.push(r.block); }
                    blocks[r.block].push(r);
                });
                blockOrder.sort((a, b) => (parseInt(a) || 0) - (parseInt(b) || 0));

                const counts = { good: 0, nomember: 0, warning: 0, critical: 0, na: 0, onTerms: 0 };
                props.forEach(r => {
                    const sc = r.standing_clean || r.standing || 'N/A';
                    if (sc === 'Good Standing') counts.good++;
                    else if (sc === 'On Terms') counts.onTerms++;
                    else if (sc === 'Delinquent') {
                        const mo = r.unpaid_arrear_months || 0;
                        if (!r.membership_fee_paid && mo < 4) counts.nomember++;
                        else if (mo >= 6) counts.critical++;
                        else counts.warning++;
                    } else counts.na++;
                });

                const statBar = `
                    <span class="text-success me-3"><i class="bi bi-check-circle-fill me-1"></i>${counts.good} Good</span>
                    ${counts.onTerms > 0 ? `<span class="me-3" style="color:#1e40af"><i class="bi bi-calendar-check-fill me-1"></i>${counts.onTerms} On Terms</span>` : ''}
                    <span class="me-3" style="color:#92400e"><i class="bi bi-exclamation-diamond-fill me-1"></i>${counts.nomember} No Membership</span>
                    <span class="me-3" style="color:#d97706"><i class="bi bi-exclamation-circle-fill me-1"></i>${counts.warning} Arrears</span>
                    <span class="text-danger me-3"><i class="bi bi-x-circle-fill me-1"></i>${counts.critical} Critical</span>
                    ${counts.na > 0 ? `<span class="text-muted"><i class="bi bi-dash-circle me-1"></i>${counts.na} N/A</span>` : ''}`;

                let mapHtml = '';
                blockOrder.forEach(blk => {
                    mapHtml += `<div class="col-sm-6 col-md-4 col-lg-3"><div class="card border-0 shadow-sm h-100"><div class="card-body py-2 px-3">
                        <div class="fw-semibold mb-2 small" style="color:#065f46"><i class="bi bi-building me-1"></i>Block ${this.sanitizeHTML(String(blk))}</div>
                        <div class="d-flex flex-wrap">`;
                    blocks[blk].forEach(r => {
                        const sc = r.standing_clean || r.standing || 'N/A';
                        const mo = r.unpaid_arrear_months || 0;
                        const ownerName = r.owner_name || 'N/A';
                        let cls, titleAttr, clickAttr = '';
                        if (sc === 'Good Standing') {
                            cls = 'tile-good'; titleAttr = `Lot ${r.lot} \u2014 ${ownerName}`;
                        } else if (sc === 'On Terms') {
                            cls = 'tile-on-terms'; titleAttr = `Lot ${r.lot} \u2014 ${ownerName} (On Terms)`;
                            clickAttr = ` data-prop-id="${r.id}" style="cursor:pointer"`;
                        } else if (sc === 'N/A') {
                            cls = 'tile-vacant'; titleAttr = `Lot ${r.lot} \u2014 Not yet billable`;
                        } else if (!r.membership_fee_paid && mo < 4) {
                            cls = 'tile-nomember'; titleAttr = `Lot ${r.lot} \u2014 ${ownerName} (No membership fee)`;
                            clickAttr = ` data-prop-id="${r.id}" style="cursor:pointer"`;
                        } else {
                            cls = mo >= 6 ? 'tile-critical' : 'tile-warning';
                            titleAttr = `Lot ${r.lot} \u2014 ${ownerName} (${mo} mo unpaid)`;
                            clickAttr = ` data-prop-id="${r.id}" style="cursor:pointer"`;
                        }
                        mapHtml += `<div class="lot-tile ${cls}" title="${this.sanitizeHTML(titleAttr)}"${clickAttr}>${this.sanitizeHTML(String(r.lot))}</div>`;
                    });
                    mapHtml += '</div></div></div></div>';
                });

                panel.innerHTML = `
                    <div class="card border-0 shadow-sm mb-3">
                        <div class="card-body py-2 px-3">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div class="d-flex gap-3 small flex-wrap">
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#d1fae5;vertical-align:middle;margin-right:4px"></span>Good Standing</span>
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#dbeafe;vertical-align:middle;margin-right:4px"></span>On Terms</span>
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#fef3c7;vertical-align:middle;margin-right:4px"></span>No Membership Fee</span>
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#fde68a;vertical-align:middle;margin-right:4px"></span>Arrears (4\u20145 mo)</span>
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#fca5a5;vertical-align:middle;margin-right:4px"></span>Arrears (6+ mo)</span>
                                    <span><span style="display:inline-block;width:14px;height:14px;border-radius:3px;background:#f1f5f9;vertical-align:middle;margin-right:4px"></span>N/A</span>
                                </div>
                                <div class="small fw-semibold text-muted">${statBar}</div>
                            </div>
                        </div>
                    </div>
                    <div class="row g-3">${mapHtml || '<div class="col-12 text-center text-muted py-5">No property data available.</div>'}</div>`;

                // Wire clickable tiles to open property overview
                panel.querySelectorAll('.lot-tile[data-prop-id]').forEach(tile => {
                    tile.addEventListener('click', () => {
                        const propId = tile.dataset.propId;
                        if (propId) this.showPropertyOverviewModal(propId);
                    });
                });
            };
