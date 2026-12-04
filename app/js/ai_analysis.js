/**
 * HOA AI Analysis Module
 * Client-side data analysis engine providing actionable insights for HOA Officers.
 * Computes trends, anomalies, risks, and recommendations from loaded module data.
 */
const HOAInsights = {

    // ═════════════════════════════════════════════════════════════════════════
    // SHARED HELPERS
    // ═════════════════════════════════════════════════════════════════════════
    _fmt(n) { return '₱' + Number(n || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
    _pct(n, d) { return d ? ((n / d) * 100).toFixed(1) + '%' : '0%'; },
    _plural(n, s, p) { return n === 1 ? s : (p || s + 's'); },
    _daysBetween(a, b) { return Math.round((new Date(b) - new Date(a)) / 86400000); },
    _monthKey(d) { const dt = new Date(d); return `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}`; },

    /**
     * Build the collapsible insights panel HTML wrapper.
     * @param {string} id      - unique panel ID
     * @param {string} title   - header text
     * @param {Array}  items   - array of {icon, color, text} insight objects
     * @param {boolean} open   - start expanded (default true)
     * @returns {string} HTML
     */
    _bindPanelPersist() {
        if (this._panelPersistBound) return;
        this._panelPersistBound = true;
        const persist = (el, isOpen) => {
            if (!el?.id?.endsWith('-body') || !el.closest('.ai-insights-panel')) return;
            try { localStorage.setItem('hoa_ai_' + el.id.slice(0, -5), isOpen ? '1' : '0'); } catch (e) { /* ignore */ }
        };
        document.addEventListener('shown.bs.collapse', (e) => persist(e.target, true));
        document.addEventListener('hidden.bs.collapse', (e) => persist(e.target, false));
    },

    panel(id, title, items, open = false) {
        if (!items || !items.length) return '';
        this._bindPanelPersist();
        let isOpen = open;
        try {
            const stored = localStorage.getItem('hoa_ai_' + id);
            if (stored === '1') isOpen = true;
            if (stored === '0') isOpen = false;
        } catch (e) { /* ignore */ }

        const bullets = items.map(i =>
            `<div class="d-flex align-items-start gap-2 mb-2">
                <i class="bi ${i.icon || 'bi-lightbulb'} text-${i.color || 'primary'} mt-1 flex-shrink-0"></i>
                <span class="small">${i.text}</span>
            </div>`
        ).join('');
        const peekSrc = items.find(i => i.color === 'danger') || items.find(i => i.color === 'warning') || items[0];
        const peek = peekSrc
            ? String(peekSrc.text).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()
            : '';

        return `
        <div class="ai-insights-panel mb-3" id="${id}">
            <button type="button" class="ai-insights-toggle" data-bs-toggle="collapse"
                    data-bs-target="#${id}-body" aria-expanded="${isOpen ? 'true' : 'false'}"
                    aria-controls="${id}-body">
                <i class="bi bi-stars ai-insights-icon" aria-hidden="true"></i>
                <span class="ai-insights-title">${title}</span>
                <span class="ai-insights-count">${items.length}</span>
                <span class="ai-insights-peek">${peek}</span>
                <i class="bi bi-chevron-down ai-insights-chevron" aria-hidden="true"></i>
            </button>
            <div class="collapse ${isOpen ? 'show' : ''}" id="${id}-body">
                <div class="ai-insights-body">${bullets}</div>
            </div>
        </div>`;
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 1. DASHBOARD ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    dashboard(data) {
        const items = [];
        if (!data) return '';
        const cr = parseFloat(data.collection_rate || 0);
        const delinqAmt = parseFloat(data.total_delinquency_amount || 0);
        const delinqCnt = parseInt(data.delinquent_count || 0);
        const totalProps = parseInt(data.total_properties || 0);
        const collections = parseFloat(data.total_collections || 0);
        const expenses = parseFloat(data.total_expenses || 0);
        const net = collections - expenses;
        const nothingBilled = collections <= 0 && delinqAmt <= 0 && expenses <= 0;

        if (nothingBilled) {
            items.push({ icon: 'bi-signpost-split', color: 'primary', text: '<strong>Nothing has been billed yet.</strong> Add properties, set the monthly dues, and record the first payment. A collection rate appears after the first billing period, not before.' });
            return this.panel('ai-dashboard', 'Insights', items);
        }

        // Collection rate assessment
        if (cr >= 85)
            items.push({ icon: 'bi-trophy-fill', color: 'success', text: `<strong>Excellent collection rate (${cr.toFixed(1)}%)</strong> — Your community is well-engaged. Continue current strategies.` });
        else if (cr >= 65)
            items.push({ icon: 'bi-exclamation-triangle-fill', color: 'warning', text: `<strong>Collection rate needs attention (${cr.toFixed(1)}%)</strong> — Consider sending payment reminders to delinquent accounts. Target: 85%+ for healthy HOA finances.` });
        else
            items.push({ icon: 'bi-x-octagon-fill', color: 'danger', text: `<strong>Critical: Low collection rate (${cr.toFixed(1)}%)</strong> — Immediate action needed. Consider demand letters, payment plans, or community meetings. This level threatens operational sustainability.` });

        // Delinquency concentration
        if (delinqCnt > 0 && totalProps > 0) {
            const pct = ((delinqCnt / totalProps) * 100).toFixed(0);
            if (pct > 30)
                items.push({ icon: 'bi-people-fill', color: 'danger', text: `<strong>${pct}% of properties are delinquent</strong> (${delinqCnt} of ${totalProps}) owing ${this._fmt(delinqAmt)}. This is a systemic issue — consider a community-wide payment drive or flexible payment plans.` });
            else if (delinqCnt > 5)
                items.push({ icon: 'bi-graph-down-arrow', color: 'warning', text: `<strong>${delinqCnt} delinquent properties</strong> owe a total of ${this._fmt(delinqAmt)}. Focus collection efforts on the top 5 highest balances for maximum impact.` });
        }

        // Surplus/deficit
        if (net < 0)
            items.push({ icon: 'bi-piggy-bank', color: 'danger', text: `<strong>Operating at a deficit</strong> — Expenses (${this._fmt(expenses)}) exceed collections (${this._fmt(collections)}) by ${this._fmt(Math.abs(net))}. Review expense categories for potential savings.` });
        else if (expenses > 0 && (expenses / collections) > 0.8)
            items.push({ icon: 'bi-wallet2', color: 'warning', text: `<strong>Tight margins</strong> — Expenses consume ${((expenses / collections) * 100).toFixed(0)}% of collections, leaving little reserve. Industry best practice is to maintain at least 3 months of operating expenses as reserve.` });
        else if (net > 0)
            items.push({ icon: 'bi-graph-up-arrow', color: 'success', text: `<strong>Healthy surplus of ${this._fmt(net)}</strong> — Collections are covering expenses well. Consider allocating surplus to reserve fund or community improvements.` });

        // Monthly trend analysis
        if (data.monthly_trend && data.monthly_trend.length >= 2) {
            const trend = data.monthly_trend;
            const latest = parseFloat(trend[trend.length - 1]?.collections || 0);
            const prev = parseFloat(trend[trend.length - 2]?.collections || 0);
            if (prev > 0) {
                const change = ((latest - prev) / prev * 100).toFixed(0);
                if (change < -20)
                    items.push({ icon: 'bi-arrow-down-circle', color: 'danger', text: `<strong>Collections dropped ${Math.abs(change)}%</strong> from last month. Investigate if this is seasonal or signals increasing delinquency.` });
                else if (change > 20)
                    items.push({ icon: 'bi-arrow-up-circle', color: 'success', text: `<strong>Collections increased ${change}%</strong> from last month — positive trend. Check if a specific strategy or payment drive contributed to this.` });
            }
        }

        return this.panel('ai-dashboard', 'Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 2. PAYMENTS LOG ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    payments(payments) {
        const items = [];
        if (!payments || !payments.length) return '';

        const total = payments.reduce((s, p) => s + parseFloat(p.amount || 0), 0);
        const byType = {};
        const byDate = {};
        const byProp = {};
        const byDow = [0, 0, 0, 0, 0, 0, 0]; // Sun-Sat

        payments.forEach(p => {
            const t = p.payment_type || 'other';
            byType[t] = (byType[t] || 0) + parseFloat(p.amount || 0);
            if (p.payment_date) {
                const mk = this._monthKey(p.payment_date);
                byDate[mk] = (byDate[mk] || 0) + parseFloat(p.amount || 0);
                byDow[new Date(p.payment_date).getDay()] += 1;
            }
            const pk = `${p.block}-${p.lot}`;
            if (!byProp[pk]) byProp[pk] = { count: 0, total: 0 };
            byProp[pk].count++;
            byProp[pk].total += parseFloat(p.amount || 0);
        });

        // Payment type concentration
        const duesPct = byType['monthly_dues'] ? ((byType['monthly_dues'] / total) * 100).toFixed(0) : 0;
        items.push({ icon: 'bi-pie-chart-fill', color: 'primary', text: `<strong>Collection mix:</strong> Monthly dues represent ${duesPct}% of total collections (${this._fmt(byType['monthly_dues'] || 0)}). ${duesPct > 90 ? 'Almost all revenue is from dues — consider diversifying with facility fees or event charges.' : duesPct < 50 ? 'Significant non-dues revenue — good diversification.' : 'Healthy mix of revenue sources.'}` });

        // Busiest payment day
        const dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        const peakDay = byDow.indexOf(Math.max(...byDow));
        const peakCount = byDow[peakDay];
        if (peakCount > 0)
            items.push({ icon: 'bi-calendar-week', color: 'info', text: `<strong>Peak payment day: ${dayNames[peakDay]}</strong> with ${peakCount} transactions — Schedule office hours and cashier availability accordingly.` });

        // Large single payments
        const sorted = [...payments].sort((a, b) => parseFloat(b.amount) - parseFloat(a.amount));
        if (sorted.length >= 3) {
            const top3 = sorted.slice(0, 3);
            const top3Total = top3.reduce((s, p) => s + parseFloat(p.amount), 0);
            const top3Pct = ((top3Total / total) * 100).toFixed(0);
            if (top3Pct > 30)
                items.push({ icon: 'bi-cash-stack', color: 'warning', text: `<strong>Top 3 payments represent ${top3Pct}% of total collections</strong> (${this._fmt(top3Total)}) — Collection is concentrated in few large payments. Track these accounts closely.` });
        }

        // Reconciliation gap
        const unreconciled = payments.filter(p => !p.is_reconciled || p.is_reconciled == 0).length;
        if (unreconciled > 0) {
            const unreconPct = ((unreconciled / payments.length) * 100).toFixed(0);
            if (unreconPct > 50)
                items.push({ icon: 'bi-exclamation-diamond', color: 'danger', text: `<strong>${unreconPct}% of payments are unreconciled</strong> (${unreconciled} of ${payments.length}) — Audit risk. Reconcile bank statements regularly to catch discrepancies early.` });
            else if (unreconciled > 10)
                items.push({ icon: 'bi-clipboard-check', color: 'warning', text: `<strong>${unreconciled} payments pending reconciliation</strong> — Schedule a reconciliation session to keep books accurate.` });
        }

        // Average payment size
        const avg = total / payments.length;
        items.push({ icon: 'bi-calculator', color: 'secondary', text: `<strong>Average payment: ${this._fmt(avg)}</strong> across ${payments.length} transactions. ${avg < 500 ? 'Many small payments suggest partial/installment behavior.' : avg > 5000 ? 'Large average suggests bulk or advance payments.' : 'Standard payment sizes.'}` });

        return this.panel('ai-payments', 'Payment Behavior Analysis', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 3. PROPERTIES ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    properties(data) {
        const items = [];
        if (!data || !data.length) return '';

        const clean = data.filter(d => !d._isGroupHeader);
        const total = clean.length;
        const delinquent = clean.filter(p => (p.standing_clean || p.standing) === 'Delinquent');
        const good = clean.filter(p => (p.standing_clean || p.standing) === 'Good Standing');
        const vacant = clean.filter(p => (p.status || '').toLowerCase() === 'vacant');
        const pasalo = clean.filter(p => p.is_pasalo == 1);
        const developer = clean.filter(p => p.acquired_by_developer == 1);
        const withAdvance = clean.filter(p => (p.advance_payment || 0) > 0);
        const totalDelinquency = delinquent.reduce((s, p) => s + (p.total_arrears || 0), 0);

        // Delinquency distribution by block
        const blockDelinq = {};
        delinquent.forEach(p => {
            const b = p.block || '?';
            if (!blockDelinq[b]) blockDelinq[b] = { count: 0, amount: 0 };
            blockDelinq[b].count++;
            blockDelinq[b].amount += (p.total_arrears || 0);
        });
        const worstBlock = Object.entries(blockDelinq).sort((a, b) => b[1].amount - a[1].amount)[0];
        if (worstBlock && worstBlock[1].count >= 3)
            items.push({ icon: 'bi-geo-alt-fill', color: 'danger', text: `<strong>Delinquency hotspot: Block ${worstBlock[0]}</strong> — ${worstBlock[1].count} delinquent properties totaling ${this._fmt(worstBlock[1].amount)}. Consider block-level outreach or community meeting.` });

        // Occupancy impact
        const delinqVacant = delinquent.filter(p => (p.status || '').toLowerCase() === 'vacant').length;
        if (delinqVacant > 0)
            items.push({ icon: 'bi-house-x', color: 'warning', text: `<strong>${delinqVacant} vacant properties are delinquent</strong> — These are harder to collect. Consider formal demand letters or lien procedures for unresponsive vacant lot owners.` });

        // Chronic delinquency (12+ months)
        const chronic = delinquent.filter(p => (p.unpaid_arrear_months || 0) >= 12);
        if (chronic.length > 0)
            items.push({ icon: 'bi-clock-history', color: 'danger', text: `<strong>${chronic.length} properties delinquent for 12+ months</strong> — Total: ${this._fmt(chronic.reduce((s, p) => s + (p.total_arrears || 0), 0))}. Escalate to legal collection or board-level resolution.` });

        // Pasalo risk
        if (pasalo.length > 0) {
            const pasaloDelinq = pasalo.filter(p => (p.standing_clean || p.standing) === 'Delinquent');
            items.push({ icon: 'bi-arrow-left-right', color: 'info', text: `<strong>${pasalo.length} pasalo (transferred) properties</strong> — ${pasaloDelinq.length} are delinquent. Ensure new owners are aware of existing balances and update contact information.` });
        }

        // Developer-acquired
        if (developer.length > 0)
            items.push({ icon: 'bi-building-gear', color: 'secondary', text: `<strong>${developer.length} developer-acquired properties</strong> (${this._pct(developer.length, total)} of total) — These are typically non-billable. Track any status changes when acquired by individual owners.` });

        // Advance payment insight
        if (withAdvance.length > 0) {
            const totalAdv = withAdvance.reduce((s, p) => s + (p.advance_payment || 0), 0);
            items.push({ icon: 'bi-piggy-bank', color: 'success', text: `<strong>${withAdvance.length} properties with advance payments</strong> totaling ${this._fmt(totalAdv)} — These are your most reliable payers. Acknowledge them in community updates.` });
        }

        // Health score
        const healthScore = total > 0 ? Math.round((good.length / total) * 100) : 0;
        const scoreColor = healthScore >= 75 ? 'success' : healthScore >= 50 ? 'warning' : 'danger';
        items.unshift({ icon: 'bi-heart-pulse-fill', color: scoreColor, text: `<strong>Community financial health: ${healthScore}/100</strong> — ${good.length} of ${total} properties in good standing. ${healthScore >= 75 ? 'Strong community compliance.' : healthScore >= 50 ? 'Room for improvement in collection efforts.' : 'Urgent attention needed — majority of properties are delinquent.'}` });

        return this.panel('ai-properties', 'Property Portfolio Analysis', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 4. PROPERTY DETAILS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    propertyDetails(details) {
        const items = [];
        if (!details) return '';

        const prop = details.property || {};
        const arrears = details.arrears || [];
        const payments = (Array.isArray(details.payments) ? details.payments : []);
        const totalArrears = parseFloat(details.total_arrears || 0);
        const advanceCredit = parseFloat(details.advance_credit || 0);
        const standing = prop.standing || 'Unknown';

        // Payment consistency
        if (payments.length >= 3) {
            const dates = payments.filter(p => p.payment_date).map(p => new Date(p.payment_date)).sort((a, b) => a - b);
            const gaps = [];
            for (let i = 1; i < dates.length; i++) gaps.push(this._daysBetween(dates[i - 1], dates[i]));
            const avgGap = gaps.reduce((s, g) => s + g, 0) / gaps.length;
            const maxGap = Math.max(...gaps);

            if (avgGap <= 35 && maxGap <= 45)
                items.push({ icon: 'bi-patch-check-fill', color: 'success', text: `<strong>Consistent payer</strong> — Pays approximately every ${Math.round(avgGap)} days. Reliable payment pattern indicates low collection risk.` });
            else if (maxGap > 90)
                items.push({ icon: 'bi-exclamation-triangle-fill', color: 'warning', text: `<strong>Irregular payment pattern</strong> — Longest gap between payments: ${maxGap} days (avg: ${Math.round(avgGap)} days). Consider proactive reminders before due dates.` });

            // Payment trend
            const recent3 = payments.slice(-3).reduce((s, p) => s + parseFloat(p.amount || 0), 0);
            const older3 = payments.slice(-6, -3).reduce((s, p) => s + parseFloat(p.amount || 0), 0);
            if (older3 > 0 && recent3 < older3 * 0.7)
                items.push({ icon: 'bi-graph-down', color: 'danger', text: `<strong>Declining payment amounts</strong> — Recent 3 payments (${this._fmt(recent3)}) are significantly lower than prior 3 (${this._fmt(older3)}). This property may be heading toward delinquency.` });
            else if (older3 > 0 && recent3 > older3 * 1.3)
                items.push({ icon: 'bi-graph-up', color: 'success', text: `<strong>Increasing payment amounts</strong> — This homeowner appears to be catching up on arrears. Encourage continued momentum.` });
        }

        // Arrear aging
        if (arrears.length > 0) {
            const unpaid = arrears.filter(a => a.status === 'unpaid' || parseFloat(a.remaining || a.amount || 0) > 0);
            if (unpaid.length > 0) {
                const oldestUnpaid = unpaid[0];
                const monthsOld = unpaid.length;
                if (monthsOld >= 12)
                    items.push({ icon: 'bi-alarm-fill', color: 'danger', text: `<strong>${monthsOld} months of unpaid dues</strong> (since ${oldestUnpaid.month || '?'}/${oldestUnpaid.year || '?'}) — ${this._fmt(totalArrears)} outstanding. Recommend escalation: demand letter → legal notice → board action.` });
                else if (monthsOld >= 6)
                    items.push({ icon: 'bi-clock-fill', color: 'warning', text: `<strong>${monthsOld} months delinquent</strong> — ${this._fmt(totalArrears)} outstanding. Send a formal notice and consider offering a structured payment plan.` });
                else if (monthsOld >= 2)
                    items.push({ icon: 'bi-clock', color: 'info', text: `<strong>${monthsOld} months behind</strong> — ${this._fmt(totalArrears)} outstanding. Early intervention now prevents chronic delinquency. A friendly reminder call or SMS is recommended.` });
            }
        }

        // Advance credit
        if (advanceCredit > 0)
            items.push({ icon: 'bi-trophy-fill', color: 'success', text: `<strong>Advance credit of ${this._fmt(advanceCredit)}</strong> — This homeowner has prepaid. Excellent financial discipline — consider recognizing in community announcements.` });

        // Overall assessment
        if (standing === 'Good Standing')
            items.push({ icon: 'bi-shield-fill-check', color: 'success', text: `<strong>Good standing</strong> — This property is current on all obligations. Continue regular engagement.` });
        else if (standing === 'Delinquent')
            items.push({ icon: 'bi-shield-fill-x', color: 'danger', text: `<strong>Delinquent account</strong> — Total outstanding: ${this._fmt(totalArrears)}. Recommended collection escalation based on aging above.` });

        return this.panel('ai-property-details', 'Property Intelligence', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 5. OWNERS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    owners(data) {
        const items = [];
        if (!data || !data.length) return '';

        const withEmail = data.filter(o => o.email && o.email.trim());
        const withPhone = data.filter(o => o.phone && o.phone.trim());
        const multiProp = data.filter(o => parseInt(o.property_count || 0) > 1);

        items.push({ icon: 'bi-person-lines-fill', color: 'primary', text: `<strong>${data.length} registered owners</strong> — ${withEmail.length} have email addresses (${this._pct(withEmail.length, data.length)}), ${withPhone.length} have phone numbers (${this._pct(withPhone.length, data.length)}).` });

        const noContact = data.filter(o => (!o.email || !o.email.trim()) && (!o.phone || !o.phone.trim()));
        if (noContact.length > 0)
            items.push({ icon: 'bi-person-x-fill', color: 'danger', text: `<strong>${noContact.length} owners have no contact information</strong> — Unable to send billing notices or SOAs to these owners. Prioritize updating their records.` });

        if (multiProp.length > 0)
            items.push({ icon: 'bi-houses', color: 'info', text: `<strong>${multiProp.length} multi-property owners</strong> — Consider consolidated billing or special liaison communication for owners managing multiple units.` });

        if (withEmail.length < data.length * 0.7)
            items.push({ icon: 'bi-envelope-x', color: 'warning', text: `<strong>Low email coverage (${this._pct(withEmail.length, data.length)})</strong> — Digital communication is limited. Run a contact info update campaign to improve SOA delivery and announcement reach.` });

        return this.panel('ai-owners', 'Owner Directory Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 6. EXPENSES ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    expenses(expenses, budgetLookup) {
        const items = [];
        if (!expenses || !expenses.length) return '';

        const total = expenses.reduce((s, e) => s + parseFloat(e.amount || 0), 0);
        const byCat = {};
        expenses.forEach(e => {
            const c = e.category || 'Uncategorized';
            if (!byCat[c]) byCat[c] = { total: 0, count: 0 };
            byCat[c].total += parseFloat(e.amount || 0);
            byCat[c].count++;
        });

        // Top category
        const sorted = Object.entries(byCat).sort((a, b) => b[1].total - a[1].total);
        if (sorted.length > 0) {
            const [topCat, topVal] = sorted[0];
            items.push({ icon: 'bi-pie-chart-fill', color: 'primary', text: `<strong>Largest expense category: ${topCat}</strong> — ${this._fmt(topVal.total)} (${this._pct(topVal.total, total)} of total) across ${topVal.count} transactions.` });
        }

        // Budget overruns
        if (budgetLookup && typeof budgetLookup === 'object') {
            const overruns = [];
            Object.entries(byCat).forEach(([cat, val]) => {
                const budget = parseFloat(budgetLookup[cat] || 0);
                if (budget > 0 && val.total > budget)
                    overruns.push({ cat, actual: val.total, budget, pct: ((val.total / budget) * 100).toFixed(0) });
            });
            if (overruns.length > 0) {
                const worst = overruns.sort((a, b) => b.pct - a.pct)[0];
                items.push({ icon: 'bi-exclamation-octagon-fill', color: 'danger', text: `<strong>${overruns.length} ${this._plural(overruns.length, 'category', 'categories')} over budget</strong> — Worst: "${worst.cat}" at ${worst.pct}% of budget (${this._fmt(worst.actual)} vs ${this._fmt(worst.budget)} budgeted). Review and reallocate if needed.` });
            }
        }

        // Spending velocity
        const months = {};
        expenses.forEach(e => {
            if (e.expense_date) {
                const mk = this._monthKey(e.expense_date);
                months[mk] = (months[mk] || 0) + parseFloat(e.amount || 0);
            }
        });
        const monthKeys = Object.keys(months).sort();
        if (monthKeys.length >= 2) {
            const latest = months[monthKeys[monthKeys.length - 1]];
            const prev = months[monthKeys[monthKeys.length - 2]];
            if (prev > 0) {
                const change = ((latest - prev) / prev * 100).toFixed(0);
                if (change > 30)
                    items.push({ icon: 'bi-arrow-up-circle-fill', color: 'danger', text: `<strong>Spending spiked ${change}% over last month</strong> (${this._fmt(latest)} vs ${this._fmt(prev)}). Investigate unusual charges and ensure proper authorization.` });
                else if (change < -30)
                    items.push({ icon: 'bi-arrow-down-circle-fill', color: 'success', text: `<strong>Spending decreased ${Math.abs(change)}%</strong> from last month — Good cost control. Verify no essential maintenance is being deferred.` });
            }
        }

        // Average expense & outliers
        const avg = total / expenses.length;
        const outliers = expenses.filter(e => parseFloat(e.amount || 0) > avg * 3);
        if (outliers.length > 0)
            items.push({ icon: 'bi-flag-fill', color: 'warning', text: `<strong>${outliers.length} high-value ${this._plural(outliers.length, 'expense')} detected</strong> (3x+ above average of ${this._fmt(avg)}). Ensure these have proper documentation and board approval.` });

        return this.panel('ai-expenses', 'Expense Intelligence', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 7. BUDGET ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    budget(totalBudgeted, totalActual, utilizationPct, categoryStats) {
        const items = [];
        if (!totalBudgeted) return '';

        const util = parseFloat(utilizationPct || 0);
        if (util > 100)
            items.push({ icon: 'bi-exclamation-triangle-fill', color: 'danger', text: `<strong>Overall budget exceeded at ${util.toFixed(0)}%</strong> — Actual spending (${this._fmt(totalActual)}) exceeds total budget (${this._fmt(totalBudgeted)}). Immediate review and amendment recommended.` });
        else if (util > 85)
            items.push({ icon: 'bi-speedometer2', color: 'warning', text: `<strong>Budget ${util.toFixed(0)}% utilized</strong> — Approaching limit. ${this._fmt(totalBudgeted - totalActual)} remaining. Monitor closely for the rest of the period.` });
        else if (util > 50)
            items.push({ icon: 'bi-speedometer', color: 'primary', text: `<strong>Budget ${util.toFixed(0)}% utilized</strong> — On track. ${this._fmt(totalBudgeted - totalActual)} remaining for the period.` });
        else
            items.push({ icon: 'bi-speedometer', color: 'success', text: `<strong>Budget only ${util.toFixed(0)}% utilized</strong> — Significant headroom. Ensure planned projects are progressing and spending isn't being unnecessarily deferred.` });

        // Category-level analysis
        if (categoryStats && typeof categoryStats === 'object') {
            const overBudget = [];
            const underUsed = [];
            Object.entries(categoryStats).forEach(([cat, stats]) => {
                const budgeted = parseFloat(stats.budgeted || 0);
                const actual = parseFloat(stats.actual || 0);
                if (budgeted > 0) {
                    const pct = (actual / budgeted) * 100;
                    if (pct > 110) overBudget.push({ cat, pct: pct.toFixed(0), over: actual - budgeted });
                    else if (pct < 25 && budgeted > 1000) underUsed.push({ cat, pct: pct.toFixed(0), remaining: budgeted - actual });
                }
            });
            if (overBudget.length > 0)
                items.push({ icon: 'bi-bar-chart-fill', color: 'danger', text: `<strong>${overBudget.length} ${this._plural(overBudget.length, 'category', 'categories')} over budget:</strong> ${overBudget.map(o => `${o.cat} (${o.pct}%, +${this._fmt(o.over)})`).join(', ')}. Reallocate from under-utilized categories or request budget amendment.` });
            if (underUsed.length > 0)
                items.push({ icon: 'bi-arrow-down-left-circle', color: 'info', text: `<strong>${underUsed.length} under-utilized ${this._plural(underUsed.length, 'category', 'categories')}:</strong> ${underUsed.map(u => `${u.cat} (${u.pct}%)`).join(', ')}. These funds could be reallocated to over-budget areas.` });
        }

        return this.panel('ai-budget', 'Budget Health Analysis', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 8. VIOLATIONS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    violations(data) {
        const items = [];
        if (!data || !data.length) return '';

        const open = data.filter(v => (v.status || '').toLowerCase() !== 'resolved' && (v.status || '').toLowerCase() !== 'dismissed');
        const resolved = data.filter(v => (v.status || '').toLowerCase() === 'resolved');
        const resolutionRate = this._pct(resolved.length, data.length);

        items.push({ icon: 'bi-clipboard-data', color: 'primary', text: `<strong>${data.length} total violations recorded</strong> — ${open.length} open, ${resolved.length} resolved (${resolutionRate} resolution rate). ${open.length > 10 ? 'High open count — expedite enforcement.' : ''}` });

        // Repeat offenders
        const byProp = {};
        data.forEach(v => {
            const pk = v.property_id || `${v.block}-${v.lot}`;
            byProp[pk] = (byProp[pk] || 0) + 1;
        });
        const repeats = Object.entries(byProp).filter(([, c]) => c >= 3).sort((a, b) => b[1] - a[1]);
        if (repeats.length > 0)
            items.push({ icon: 'bi-person-exclamation', color: 'danger', text: `<strong>${repeats.length} repeat offender${repeats.length > 1 ? 's' : ''}</strong> (3+ violations). Top: ${repeats.slice(0, 3).map(([k, c]) => `Property ${k} (${c}×)`).join(', ')}. Consider fines or escalated enforcement.` });

        // Violation types
        const byType = {};
        data.forEach(v => { byType[v.violation_type || 'Other'] = (byType[v.violation_type || 'Other'] || 0) + 1; });
        const topType = Object.entries(byType).sort((a, b) => b[1] - a[1])[0];
        if (topType)
            items.push({ icon: 'bi-tag-fill', color: 'warning', text: `<strong>Most common violation: "${topType[0]}"</strong> (${topType[1]} occurrences, ${this._pct(topType[1], data.length)} of all). Consider targeted awareness campaigns or signage.` });

        return this.panel('ai-violations', 'Compliance Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 9. CAR STICKERS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    stickers(data, totalProperties) {
        const items = [];
        if (!data || !data.length) return '';

        const byProp = {};
        data.forEach(s => {
            const pk = `${s.block}-${s.lot}`;
            if (!byProp[pk]) byProp[pk] = [];
            byProp[pk].push(s);
        });
        const propsWithStickers = Object.keys(byProp).length;
        const multiCar = Object.values(byProp).filter(v => v.length > 1);

        items.push({ icon: 'bi-car-front-fill', color: 'primary', text: `<strong>${data.length} registered vehicles</strong> across ${propsWithStickers} properties. ${totalProperties ? `${this._pct(propsWithStickers, totalProperties)} vehicle registration compliance.` : ''}` });

        if (multiCar.length > 0)
            items.push({ icon: 'bi-stack', color: 'info', text: `<strong>${multiCar.length} properties with multiple vehicles</strong> (up to ${Math.max(...multiCar.map(m => m.length))} cars). Monitor for parking capacity and visitor pass needs.` });

        // No plate numbers
        const noPlate = data.filter(s => !s.plate_number || s.plate_number.trim() === '');
        if (noPlate.length > 0)
            items.push({ icon: 'bi-exclamation-circle', color: 'warning', text: `<strong>${noPlate.length} stickers without plate numbers</strong> — Incomplete records make security verification difficult. Request owners to update vehicle details.` });

        // Year distribution
        const byYear = {};
        data.forEach(s => { if (s.year_issued) byYear[s.year_issued] = (byYear[s.year_issued] || 0) + 1; });
        const years = Object.keys(byYear).sort();
        const currentYear = new Date().getFullYear();
        const oldStickers = data.filter(s => s.year_issued && parseInt(s.year_issued) < currentYear - 1);
        if (oldStickers.length > 0)
            items.push({ icon: 'bi-calendar-x', color: 'warning', text: `<strong>${oldStickers.length} stickers are 2+ years old</strong> — Consider a renewal program to keep vehicle records current and improve gate security.` });

        return this.panel('ai-stickers', 'Vehicle Registration Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 10. ANNOUNCEMENTS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    announcements(data) {
        const items = [];
        if (!data || !data.length) return '';

        const recent30 = data.filter(a => {
            const d = new Date(a.created_at || a.posted_date);
            return (Date.now() - d.getTime()) < 30 * 86400000;
        });
        items.push({ icon: 'bi-megaphone-fill', color: 'primary', text: `<strong>${data.length} total announcements</strong> — ${recent30.length} posted in the last 30 days. ${recent30.length === 0 ? 'No recent announcements — regular updates keep homeowners informed and engaged.' : recent30.length >= 5 ? 'Active communication — great engagement.' : 'Moderate posting frequency.'}` });

        // Content length analysis
        const shortAnnouncements = data.filter(a => (a.content || '').length < 50);
        if (shortAnnouncements.length > data.length * 0.5)
            items.push({ icon: 'bi-text-paragraph', color: 'info', text: `<strong>Many brief announcements</strong> — Over half have short content. Consider adding more context and details to improve homeowner understanding.` });

        return this.panel('ai-announcements', 'Communication Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 11. EVENTS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    events(data) {
        const items = [];
        if (!data || !data.length) return '';

        const now = new Date();
        const upcoming = data.filter(e => new Date(e.event_date) > now);
        const past = data.filter(e => new Date(e.event_date) <= now);
        const totalRsvps = data.reduce((s, e) => s + parseInt(e.rsvp_count || 0), 0);

        items.push({ icon: 'bi-calendar-event-fill', color: 'primary', text: `<strong>${data.length} events</strong> — ${upcoming.length} upcoming, ${past.length} past. Total RSVPs: ${totalRsvps}.` });

        if (upcoming.length === 0)
            items.push({ icon: 'bi-calendar-x', color: 'warning', text: `<strong>No upcoming events scheduled</strong> — Regular community events improve engagement and foster neighborly relations. Consider scheduling a general assembly or social event.` });

        // Category diversity
        const cats = {};
        data.forEach(e => { cats[e.category || 'general'] = (cats[e.category || 'general'] || 0) + 1; });
        const catCount = Object.keys(cats).length;
        if (catCount <= 1)
            items.push({ icon: 'bi-collection', color: 'info', text: `<strong>Limited event variety</strong> — All events are in one category. Consider diversifying: social gatherings, safety drills, general assemblies, maintenance drives.` });

        // RSVP analysis
        const lowRsvp = past.filter(e => parseInt(e.rsvp_count || 0) < 5 && e.max_rsvp);
        if (lowRsvp.length > 0 && past.length > 0)
            items.push({ icon: 'bi-people', color: 'warning', text: `<strong>${lowRsvp.length} past events had low RSVP turnout</strong> — Consider adjusting event timing, topics, or promotion strategies. Weekend events typically get better attendance.` });

        return this.panel('ai-events', 'Community Engagement Analysis', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 12. BOOKINGS (FACILITY) ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    bookings(stats) {
        const items = [];
        if (!stats) return '';

        const total = parseInt(stats.total_bookings || 0);
        const confirmed = parseInt(stats.confirmed || 0);
        const cancelled = parseInt(stats.cancelled || 0);
        const revenue = parseFloat(stats.total_revenue || 0);

        items.push({ icon: 'bi-calendar-check-fill', color: 'primary', text: `<strong>${total} facility bookings</strong> — ${confirmed} confirmed, ${cancelled} cancelled. ${revenue > 0 ? `Total revenue: ${this._fmt(revenue)}.` : ''}` });

        if (cancelled > 0 && total > 0) {
            const cancelRate = ((cancelled / total) * 100).toFixed(0);
            if (cancelRate > 30)
                items.push({ icon: 'bi-x-circle', color: 'danger', text: `<strong>High cancellation rate: ${cancelRate}%</strong> — Consider implementing a cancellation policy or deposit system to reduce no-shows.` });
        }

        if (stats.peak_day)
            items.push({ icon: 'bi-star-fill', color: 'info', text: `<strong>Most popular booking day: ${stats.peak_day}</strong> — Plan facility maintenance during low-demand periods to maximize availability.` });

        if (total > 0 && revenue === 0)
            items.push({ icon: 'bi-cash', color: 'warning', text: `<strong>No booking revenue recorded</strong> — If facility use incurs fees, ensure charges are being captured in the system.` });

        return this.panel('ai-bookings', 'Facility Usage Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 13. MAINTENANCE REQUESTS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    maintenance(data) {
        const items = [];
        if (!data || !data.length) return '';

        const open = data.filter(m => m.status === 'open');
        const inProgress = data.filter(m => m.status === 'in_progress');
        const urgent = data.filter(m => (m.priority || '').toLowerCase() === 'urgent' || (m.priority || '').toLowerCase() === 'high');
        const completed = data.filter(m => m.status === 'completed');

        items.push({ icon: 'bi-wrench-adjustable-circle-fill', color: 'primary', text: `<strong>${data.length} total requests</strong> — ${open.length} open, ${inProgress.length} in progress, ${completed.length} completed.` });

        // Urgent backlog
        const urgentOpen = urgent.filter(m => m.status !== 'completed');
        if (urgentOpen.length > 0)
            items.push({ icon: 'bi-exclamation-octagon-fill', color: 'danger', text: `<strong>${urgentOpen.length} urgent/high-priority requests still open</strong> — Prioritize immediate attention to prevent escalation or safety concerns.` });

        // Completion rate
        if (data.length >= 5) {
            const completionRate = ((completed.length / data.length) * 100).toFixed(0);
            if (completionRate < 50)
                items.push({ icon: 'bi-hourglass-split', color: 'warning', text: `<strong>Low completion rate: ${completionRate}%</strong> — Over half of maintenance requests are still pending. Review resource allocation and contractor availability.` });
        }

        // Cost analysis
        const totalCost = data.reduce((s, m) => s + parseFloat(m.actual_cost || m.estimated_cost || 0), 0);
        if (totalCost > 0) {
            const overBudget = data.filter(m => m.actual_cost && m.estimated_cost && parseFloat(m.actual_cost) > parseFloat(m.estimated_cost) * 1.2);
            if (overBudget.length > 0)
                items.push({ icon: 'bi-currency-exchange', color: 'warning', text: `<strong>${overBudget.length} jobs exceeded estimates by 20%+</strong> — Improve estimation accuracy or require pre-approval for cost overruns.` });
        }

        return this.panel('ai-maintenance', 'Maintenance Operations Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 14. REFUNDS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    refunds(activeRefunds, completedRefunds) {
        const items = [];
        const all = [...(activeRefunds || []), ...(completedRefunds || [])];
        if (!all.length) return '';

        const pending = (activeRefunds || []).filter(r => (r.status || '').toLowerCase() === 'pending');
        const approved = all.filter(r => (r.status || '').toLowerCase() === 'approved' || (r.status || '').toLowerCase() === 'paid');
        const forfeited = all.filter(r => (r.status || '').toLowerCase() === 'forfeited');
        const totalRefundAmt = approved.reduce((s, r) => s + parseFloat(r.refund_amount || r.amount || 0), 0);

        items.push({ icon: 'bi-arrow-return-left', color: 'primary', text: `<strong>${all.length} bond refund records</strong> — ${pending.length} pending review, ${approved.length} approved/paid, ${forfeited.length} forfeited.` });

        if (pending.length > 5)
            items.push({ icon: 'bi-clock-fill', color: 'warning', text: `<strong>${pending.length} refund requests awaiting review</strong> — Long processing times frustrate homeowners. Aim to process within 30 days of submission.` });

        if (forfeited.length > 0 && all.length > 0) {
            const forRate = ((forfeited.length / all.length) * 100).toFixed(0);
            items.push({ icon: 'bi-shield-x', color: 'info', text: `<strong>${forRate}% forfeiture rate</strong> (${forfeited.length} of ${all.length}) — Document forfeiture reasons clearly for dispute prevention and transparency.` });
        }

        return this.panel('ai-refunds', 'Bond Refund Analysis', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 15. COMMUNICATIONS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    communications(data) {
        const items = [];
        if (!data || !data.length) return '';

        const adminMsgs = data.filter(m => m.is_admin == 1);
        const homeownerMsgs = data.filter(m => m.is_admin != 1);
        const unread = data.filter(m => m.is_read == 0 && m.is_admin != 1);

        items.push({ icon: 'bi-chat-dots-fill', color: 'primary', text: `<strong>${data.length} messages</strong> — ${adminMsgs.length} from admin, ${homeownerMsgs.length} from homeowners. ${unread.length > 0 ? `<span class="text-danger fw-bold">${unread.length} unread homeowner messages require attention.</span>` : 'All caught up!'}` });

        return this.panel('ai-communications', 'Messaging Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 16. INVENTORY ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    inventory(data) {
        const items = [];
        if (!data || !data.length) return '';

        const active = data.filter(i => (i.status || '').toLowerCase() !== 'retired');
        const rentable = data.filter(i => i.is_rentable == 1);
        const maintenance = data.filter(i => (i.status || '').toLowerCase() === 'maintenance');

        items.push({ icon: 'bi-box-seam-fill', color: 'primary', text: `<strong>${data.length} inventory items</strong> — ${active.length} active, ${rentable.length} rentable, ${maintenance.length} in maintenance.` });

        if (maintenance.length > 0)
            items.push({ icon: 'bi-tools', color: 'warning', text: `<strong>${maintenance.length} items in maintenance</strong> — Review repair timelines to restore availability. Extended maintenance may indicate need for replacement.` });

        const lowQty = data.filter(i => parseInt(i.quantity || 0) <= 1 && (i.status || '').toLowerCase() === 'active');
        if (lowQty.length > 0)
            items.push({ icon: 'bi-exclamation-triangle', color: 'warning', text: `<strong>${lowQty.length} items at low stock</strong> (qty ≤ 1). Check if replacements or reorders are needed.` });

        return this.panel('ai-inventory', 'Inventory Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 17. RENTALS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    rentals(activeRentals, rentalHistory) {
        const items = [];
        const all = [...(activeRentals || []), ...(rentalHistory || [])];
        if (!all.length) return '';

        items.push({ icon: 'bi-arrow-left-right', color: 'primary', text: `<strong>${all.length} rental transactions</strong> — ${(activeRentals || []).length} currently active, ${(rentalHistory || []).length} completed.` });

        // Overdue
        const overdue = (activeRentals || []).filter(r => r.expected_return_date && new Date(r.expected_return_date) < new Date());
        if (overdue.length > 0)
            items.push({ icon: 'bi-alarm-fill', color: 'danger', text: `<strong>${overdue.length} overdue ${this._plural(overdue.length, 'rental')}</strong> — Equipment not returned by expected date. Follow up immediately to maintain availability.` });

        return this.panel('ai-rentals', 'Equipment Rental Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 18. DOCUMENTS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    documents(data) {
        const items = [];
        if (!data || !data.length) return '';

        const publicDocs = data.filter(d => d.is_public == 1);
        const byCategory = {};
        data.forEach(d => { byCategory[d.category || 'Uncategorized'] = (byCategory[d.category || 'Uncategorized'] || 0) + 1; });

        items.push({ icon: 'bi-folder-fill', color: 'primary', text: `<strong>${data.length} documents</strong> in ${Object.keys(byCategory).length} ${this._plural(Object.keys(byCategory).length, 'category', 'categories')} — ${publicDocs.length} public, ${data.length - publicDocs.length} officers-only.` });

        // Stale documents
        const sixMonthsAgo = Date.now() - 180 * 86400000;
        const recentUploads = data.filter(d => new Date(d.uploaded_at || d.created_at) > new Date(sixMonthsAgo));
        if (recentUploads.length === 0)
            items.push({ icon: 'bi-clock-history', color: 'warning', text: `<strong>No documents uploaded in 6+ months</strong> — Keep records current. Upload meeting minutes, updated bylaws, and financial reports regularly.` });

        return this.panel('ai-documents', 'Document Repository Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 19. PAYMENT PROOFS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    paymentProofs(data) {
        const items = [];
        if (!data || !data.length) return '';

        const pending = data.filter(p => (p.status || 'Pending').toLowerCase() === 'pending');
        const verified = data.filter(p => (p.status || '').toLowerCase() === 'verified');
        const rejected = data.filter(p => (p.status || '').toLowerCase() === 'rejected');

        items.push({ icon: 'bi-camera-fill', color: 'primary', text: `<strong>${data.length} payment proofs submitted</strong> — ${verified.length} verified, ${rejected.length} rejected, ${pending.length} pending review.` });

        if (pending.length > 0)
            items.push({ icon: 'bi-hourglass-split', color: 'warning', text: `<strong>${pending.length} proofs awaiting verification</strong> — Process promptly to update homeowner balances and maintain trust. Delayed verification leads to complaints.` });

        if (rejected.length > 0 && data.length > 0) {
            const rejRate = ((rejected.length / data.length) * 100).toFixed(0);
            if (rejRate > 20)
                items.push({ icon: 'bi-x-circle', color: 'danger', text: `<strong>High rejection rate: ${rejRate}%</strong> — Homeowners may need clearer payment instructions or proof submission guidelines.` });
        }

        return this.panel('ai-payment-proofs', 'Payment Verification Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 20. GUARD ACCOUNTS ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    guardAccounts(data) {
        const items = [];
        if (!data || !data.length) return '';

        const online = data.filter(g => (g.status || '').toLowerCase() === 'online' || g.is_online == 1);
        items.push({ icon: 'bi-shield-lock-fill', color: 'primary', text: `<strong>${data.length} guard accounts</strong> — ${online.length} currently online. ${online.length === 0 ? '<span class="text-danger">No guards online — verify gate security coverage.</span>' : ''}` });

        // Inactive accounts
        const inactive = data.filter(g => {
            if (!g.last_active) return true;
            return (Date.now() - new Date(g.last_active).getTime()) > 30 * 86400000;
        });
        if (inactive.length > 0)
            items.push({ icon: 'bi-person-slash', color: 'warning', text: `<strong>${inactive.length} guard accounts inactive for 30+ days</strong> — Review if these accounts should be deactivated for security.` });

        return this.panel('ai-guards', 'Security Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 21. AUDIT LOG ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    auditLog(data) {
        const items = [];
        if (!data || !data.length) return '';

        const byUser = {};
        const byAction = {};
        data.forEach(log => {
            byUser[log.user || log.username || 'Unknown'] = (byUser[log.user || log.username || 'Unknown'] || 0) + 1;
            byAction[log.action || log.action_type || 'unknown'] = (byAction[log.action || log.action_type || 'unknown'] || 0) + 1;
        });

        const topUser = Object.entries(byUser).sort((a, b) => b[1] - a[1])[0];
        const topAction = Object.entries(byAction).sort((a, b) => b[1] - a[1])[0];

        items.push({ icon: 'bi-journal-text', color: 'primary', text: `<strong>${data.length} audit entries</strong> by ${Object.keys(byUser).length} users. Most active: ${topUser ? `${topUser[0]} (${topUser[1]} actions)` : 'N/A'}.` });

        if (topAction)
            items.push({ icon: 'bi-activity', color: 'info', text: `<strong>Most common action: "${topAction[0]}"</strong> (${topAction[1]} occurrences). ${topAction[0].toLowerCase().includes('delete') ? '<span class="text-danger">High delete activity — verify authorized data removal.</span>' : ''}` });

        // Off-hours activity
        const offHours = data.filter(log => {
            const h = new Date(log.created_at || log.timestamp).getHours();
            return h < 6 || h > 22;
        });
        if (offHours.length > data.length * 0.1)
            items.push({ icon: 'bi-moon-stars-fill', color: 'warning', text: `<strong>${offHours.length} actions performed outside business hours</strong> (before 6AM or after 10PM). This may be normal, but verify no unauthorized access.` });

        return this.panel('ai-audit-log', 'System Activity Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 22. POS ANALYSIS (after transaction)
    // ═════════════════════════════════════════════════════════════════════════
    pos(propertyData, transactionHistory) {
        const items = [];
        if (!propertyData) return '';

        const standing = propertyData.standing || 'Unknown';
        const balance = parseFloat(propertyData.total_arrears || 0);

        if (standing === 'Delinquent')
            items.push({ icon: 'bi-exclamation-triangle-fill', color: 'warning', text: `<strong>Delinquent account</strong> — ${this._fmt(balance)} outstanding. Consider offering a payment plan if homeowner cannot pay in full.` });
        else if (standing === 'Good Standing')
            items.push({ icon: 'bi-check-circle-fill', color: 'success', text: `<strong>Account in good standing</strong> — Processing regular payment. Thank the homeowner for timely payment.` });

        return this.panel('ai-pos', 'Transaction Context', items, false);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 23. TENANT MANAGEMENT ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    tenants(data) {
        const items = [];
        if (!data || !data.length) return '';

        const active = data.filter(t => (t.status || '').toLowerCase() !== 'moved_out' && (t.status || '').toLowerCase() !== 'inactive');
        items.push({ icon: 'bi-person-badge-fill', color: 'primary', text: `<strong>${data.length} tenant records</strong> — ${active.length} currently active. Tenants should be informed of community rules and billing policies.` });

        // Lease expiry
        const expiringSoon = active.filter(t => {
            if (!t.lease_end_date) return false;
            const daysLeft = this._daysBetween(new Date(), new Date(t.lease_end_date));
            return daysLeft >= 0 && daysLeft <= 60;
        });
        if (expiringSoon.length > 0)
            items.push({ icon: 'bi-calendar-minus', color: 'warning', text: `<strong>${expiringSoon.length} leases expiring within 60 days</strong> — Coordinate with property owners regarding renewals and updated tenant information.` });

        return this.panel('ai-tenants', 'Tenant Management Insights', items);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 24. LETTER TEMPLATES ANALYSIS
    // ═════════════════════════════════════════════════════════════════════════
    letterTemplates(data) {
        const items = [];
        if (!data || !data.length) return '';
        items.push({ icon: 'bi-envelope-paper-fill', color: 'primary', text: `<strong>${data.length} letter templates</strong> available. Regular use of formal notice templates ensures consistent and legally defensible communication with homeowners.` });
        return this.panel('ai-letters', 'Template Management', items, false);
    },

    // ═════════════════════════════════════════════════════════════════════════
    // 25. REPORT CENTER (guidance only)
    // ═════════════════════════════════════════════════════════════════════════
    reportCenter() {
        const items = [
            { icon: 'bi-lightbulb-fill', color: 'info', text: `<strong>Recommended reports for this period:</strong> Delinquency Aging Report (prioritize collections), Monthly Collection Summary (track cash flow), Budget vs Actual (financial oversight).` },
            { icon: 'bi-shield-check', color: 'success', text: `<strong>Audit tip:</strong> Export Payment Reconciliation and Expense Detail reports monthly. Cross-reference with bank statements to catch discrepancies.` }
        ];
        return this.panel('ai-reports', 'Report Recommendations', items, false);
    },
};

// Make globally available
window.HOAInsights = HOAInsights;
