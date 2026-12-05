'use strict';
/**
 * tests/e2e_payments_split_ui.js  (HOAPH payments: "membership fee or dues first?")
 *
 * Runs the REAL app/js/modules/payments.js in a real browser against a stubbed App and a stubbed API. Nothing here
 * touches a network or a server.
 *
 *   node tests/e2e_payments_split_ui.js
 *
 * Covers the Review & Confirm modal of New Payment:
 *   - when the amount cannot cover the membership fee AND the unpaid dues, the officer is asked which comes first,
 *     membership first is picked by default, and the breakdown and the note under it follow the choice;
 *   - the choice travels with the payment (allocation.membership), including 0 for "dues first" on a small amount;
 *   - when the amount covers everything, or there are no unpaid dues, or only membership is paid, nothing is asked
 *     and no allocation is sent (the server keeps its membership-first default);
 *   - the Tendered/amount-due default no longer adds a month of advance dues when only a membership fee is owed.
 */
const path = require('node:path');
const { chromium } = require('playwright');

const PAYMENTS = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'payments.js');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

async function setup(browser) {
    const page = await (await browser.newContext({ viewport: { width: 1200, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="page"></div></body></html>');
    await page.evaluate(() => {
        window.__calls = [];
        window.bootstrap = { Modal: class { show() {} hide() {} static getInstance() { return null; } }, Tab: class {}, Tooltip: class {}, Toast: class {} };
        const base = {
            user: { role: 'superadmin', username: 'tester' },
            settings: {},
            _posNextOR: '77',
            _posNextAR: '',
            isUpdatingPayment: false,
            sanitizeHTML: (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;'),
            formatCurrency: (n) => '₱' + (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
            buildLookupOptionsHTML: () => '<option value="Cash" selected>Cash</option>',
            showNotification() {},
            notify: { success() {}, warning() {}, info() {}, error() {}, async confirm() { return true; } },
            async api(action, payload, method) {
                window.__calls.push({ action, payload: JSON.parse(JSON.stringify(payload || {})), method });
                // An error answer keeps the modal on screen so the test can read it; the payload is what matters here.
                return { status: 'error', message: 'stubbed' };
            },
        };
        window.App = new Proxy(base, {
            get(t, k) {
                if (k in t) return t[k];
                if (typeof k === 'symbol' || k === 'then') return undefined;
                return function () { return Promise.resolve(); };
            },
            set(t, k, v) { t[k] = v; return true; },
        });
    });
    await page.addScriptTag({ path: PAYMENTS });
    return { page, errors };
}

/** Put the page in the state New Payment is in when the officer presses Review: the form on screen, then the modal. */
async function openReview(page, { tender, membership = 1000, arrears = [500, 500], payDues = true, payMembership = true }) {
    await page.evaluate(async ([tenderAmount, membershipDue, arrearList, dues, mem]) => {
        document.getElementById('modal-container')?.remove();
        document.getElementById('page').innerHTML = `
            <select id="property_id_select"><option value="1" selected>Blk 7 Lot 1 - Test Owner</option></select>
            <div id="pos-form">
                ${arrearList.map((a, i) => `<div class="soa-item" data-amount="${a}">Month ${i + 1} ${a}</div>`).join('')}
                ${mem ? `<input type="checkbox" id="pay-membership-checkbox" data-cost="${membershipDue}" checked disabled>` : ''}
            </div>`;
        await App.showPaymentSummaryModal({
            property_id: '1', payment_amount: String(tenderAmount), payment_date: '2026-12-05',
            pay_dues: dues, pay_membership: mem, bond_type: null, car_sticker_type: null, service_product_id: null,
        });
    }, [tender, membership, arrears, payDues, payMembership]);
}
const rowText = (page, id) => page.evaluate((i) => { const r = document.getElementById(i); return r ? { text: r.textContent.replace(/\s+/g, ' ').trim(), hidden: r.style.display === 'none' } : null; }, id);
const noteText = (page) => page.evaluate(() => { const n = document.getElementById('split-note'); return n ? { text: n.textContent.replace(/\s+/g, ' ').trim(), hidden: n.style.display === 'none' } : null; });
const hasChooser = (page) => page.evaluate(() => !!document.getElementById('split-chooser'));
const picked = (page) => page.evaluate(() => { const r = document.querySelector('input[name="pay-split-choice"]:checked'); return r ? r.value : null; });
async function confirm(page) {
    await page.evaluate(() => { window.__calls.length = 0; });
    await page.click('#confirm-payment-btn');
    await page.waitForFunction(() => window.__calls.some((c) => c.action === 'process_payment'));
    return page.evaluate(() => window.__calls.find((c) => c.action === 'process_payment').payload);
}

(async () => {
    const browser = await chromium.launch();
    try {
        // ── 1. the amount covers the fee and part of the dues: ask
        console.log('\n── 1,200 against a 1,000 membership fee and 1,000 of unpaid dues');
        let { page, errors } = await setup(browser);
        await openReview(page, { tender: 1200 });
        check(errors.length === 0, '1.0 the review modal renders without a script error', errors.join(' | '));
        check(await hasChooser(page), '1.1 the officer is asked which to settle first');
        check(await picked(page) === 'membership_first', '1.2 membership first is picked by default');
        let m = await rowText(page, 'split-row-membership'), d = await rowText(page, 'split-row-dues');
        check(m && !m.hidden && /Membership Fee.*₱1,000\.00/.test(m.text), '1.3 membership first: the membership row shows 1,000.00', m && m.text);
        check(d && !d.hidden && /Association Dues.*₱200\.00/.test(d.text), '1.4 membership first: the dues row shows 200.00', d && d.text);
        let note = await noteText(page);
        check(note && note.hidden, '1.5 nothing is flagged while the fee is paid in full');

        await page.check('#split-choice-dues');
        m = await rowText(page, 'split-row-membership'); d = await rowText(page, 'split-row-dues');
        check(m && !m.hidden && /Membership Fee.*₱200\.00/.test(m.text), '1.6 dues first: the membership row shows what is left after the dues (200.00)', m && m.text);
        check(d && !d.hidden && /Association Dues.*₱1,000\.00/.test(d.text), '1.7 dues first: the dues row shows 1,000.00', d && d.text);
        note = await noteText(page);
        check(note && !note.hidden && /dues are settled first/i.test(note.text) && /₱200\.00 of the ₱1,000\.00 membership fee/.test(note.text) && /stays due/.test(note.text), '1.8 the note explains the split and that the rest of the fee stays due', note && note.text);
        let sent = await confirm(page);
        check(sent.allocation && sent.allocation.membership === 200, '1.9 the payment carries allocation.membership = 200', JSON.stringify(sent.allocation));
        check(sent.pay_dues === true && sent.pay_membership === true && sent.payment_amount === '1200', '1.10 the rest of the payment is unchanged');

        await page.check('#split-choice-membership');
        m = await rowText(page, 'split-row-membership'); d = await rowText(page, 'split-row-dues');
        check(/₱1,000\.00/.test(m.text) && /₱200\.00/.test(d.text), '1.11 switching back restores membership first (1,000.00 / 200.00)');
        sent = await confirm(page);
        check(sent.allocation && sent.allocation.membership === 1000, '1.12 back on membership first the payment carries 1,000');
        await page.close();

        // ── 2. small amount: dues first leaves nothing for membership
        console.log('\n── 600 against the same lot');
        ({ page, errors } = await setup(browser));
        await openReview(page, { tender: 600 });
        check(await hasChooser(page), '2.1 asked again');
        m = await rowText(page, 'split-row-membership'); d = await rowText(page, 'split-row-dues');
        check(/Membership Fee.*₱600\.00/.test(m.text) && d.hidden, '2.2 membership first: all 600 is membership, the dues row is hidden', `${m.text} | hidden=${d.hidden}`);
        note = await noteText(page);
        check(note && !note.hidden && /covers ₱600\.00 of the ₱1,000\.00 membership fee/.test(note.text), '2.3 the note says how much of the fee this covers', note && note.text);
        await page.check('#split-choice-dues');
        m = await rowText(page, 'split-row-membership'); d = await rowText(page, 'split-row-dues');
        check(m.hidden && !d.hidden && /₱600\.00/.test(d.text), '2.4 dues first: no membership row, 600.00 on dues', `${m.text} | hidden=${m.hidden} | ${d.text}`);
        note = await noteText(page);
        check(note && !note.hidden && /membership fee is not included and stays due/.test(note.text), '2.5 the note says the membership fee is not included', note && note.text);
        sent = await confirm(page);
        check(sent.allocation && sent.allocation.membership === 0, '2.6 dues first on a small amount sends allocation.membership = 0', JSON.stringify(sent.allocation));
        await page.close();

        // ── 3. nothing to choose
        console.log('\n── When there is nothing to choose');
        ({ page, errors } = await setup(browser));
        await openReview(page, { tender: 2500 });
        check(!(await hasChooser(page)), '3.1 an amount that covers everything asks nothing');
        d = await rowText(page, 'split-row-dues');
        check(/₱1,500\.00/.test(d.text), '3.2 membership 1,000 and the remaining 1,500 on dues', d.text);
        sent = await confirm(page);
        check(!('allocation' in sent), '3.3 no allocation is sent: the server keeps membership first');
        await page.close();

        ({ page, errors } = await setup(browser));
        await openReview(page, { tender: 600, arrears: [] });
        check(!(await hasChooser(page)), '3.4 no unpaid dues: nothing to choose between');
        sent = await confirm(page);
        check(!('allocation' in sent), '3.5 and no allocation is sent');
        await page.close();

        ({ page, errors } = await setup(browser));
        await openReview(page, { tender: 600, payDues: false });
        check(!(await hasChooser(page)), '3.6 membership paid on its own: no question');
        d = await rowText(page, 'split-row-dues');
        check(d === null, '3.7 and there is no dues row');
        await page.close();

        ({ page, errors } = await setup(browser));
        await openReview(page, { tender: 600, membership: 0, payMembership: false });
        check(!(await hasChooser(page)), '3.8 dues only: no question');
        d = await rowText(page, 'split-row-dues');
        check(d && !d.hidden && /₱600\.00/.test(d.text), '3.9 the whole amount is on dues', d && d.text);
        check(errors.length === 0, '3.10 no script errors in any of the cases', errors.join(' | '));
        await page.close();

        // ── 4. the amount due the form opens with
        console.log('\n── The amount the form opens with');
        const advanceDefault = async (membershipBalance) => {
            const s = await setup(browser);
            const v = await s.page.evaluate(async (balance) => {
                document.getElementById('page').innerHTML = '<div id="pos-form"></div>';
                await App.renderPaymentForm('dues', {
                    unpaid_arrears: [], bond_status: {}, monthly_due_amount: 800,
                    membership_due: { amount: balance, balance, required: 3200, paid: 3200 - balance, description: 'Membership Fee' },
                });
                const el = document.getElementById('advance-months');
                const tender = document.querySelector('input[name="payment_amount"]');
                return el ? { value: el.value, tender: tender ? tender.value : null } : null;
            }, membershipBalance);
            const errs = s.errors.slice();
            await s.page.close();
            return { v, errs };
        };
        let r = await advanceDefault(3200);
        check(r.errs.length === 0, '4.0 the form renders without a script error', r.errs.join(' | '));
        check(r.v && r.v.value === '0', '4.1 membership still owed and nothing else: no advance month is added (0)', JSON.stringify(r.v));
        check(r.v && r.v.tender === '3200.00', '4.2 so the Tendered amount opens at just the 3,200.00 membership fee', JSON.stringify(r.v));
        r = await advanceDefault(0);
        check(r.v && r.v.value === '1' && r.v.tender === '800.00', '4.3 membership settled and nothing else owed: one month of advance dues (800.00), as before', JSON.stringify(r.v));
    } finally {
        await browser.close();
    }
    console.log(`\nResults: ${passed}/${passed + failed} passed`);
    if (failures.length) { console.log('Failures:'); failures.forEach((f) => console.log('  ✗ ' + f)); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
