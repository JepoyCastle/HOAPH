'use strict';
/**
 * tests/e2e_billing_ui.js  (HOAPH-PRICING)
 *
 * Drives the REAL front end (index.html + js/saas_app.js) in a real browser (Playwright) against a
 * mocked API, so the billing screens can be checked without a server, a database or anyone's login:
 *
 *   node tests/e2e_billing_ui.js
 *
 * It serves the repository root on a local port, intercepts every request to php/api.php and answers
 * with canned JSON for each scenario, then reads what the page actually shows. Nothing here talks to
 * the network, PayMongo or production, and nothing is ever clicked that would charge anyone (the
 * Subscribe button is only checked for being present/disabled).
 */
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const ROOT = path.resolve(__dirname, '..');
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.svg': 'image/svg+xml', '.png': 'image/png', '.json': 'application/json' };

let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

function startServer() {
    return new Promise((resolve) => {
        const srv = http.createServer((req, res) => {
            const url = new URL(req.url, 'http://localhost');
            let p = decodeURIComponent(url.pathname);
            if (p === '/') p = '/index.html';
            const file = path.join(ROOT, p);
            if (!file.startsWith(ROOT) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.statusCode = 404; res.end('not found'); return; }
            res.setHeader('Content-Type', MIME[path.extname(file)] || 'application/octet-stream');
            fs.createReadStream(file).pipe(res);
        });
        srv.listen(0, '127.0.0.1', () => resolve(srv));
    });
}

// ── Canned API ───────────────────────────────────────────────────────────────
const user = { id: 1, full_name: 'QA Probe', email: 'probe@example.test', role: 'owner' };
function dashboard({ count, billing, sub = null, trialDays = 10, status = 'active', wizard = true }) {
    return {
        status: 'success',
        data: {
            user,
            tenant: { id: 1, hoa_name: 'Probe HOA', slug: 'probe', plan: 'trial', status, instance_url: 'https://probe.hoaph.site', created_at: '2026-12-01 00:00:00', admin_login: user.email },
            subscription_summary: sub,
            recent_invoices: [], recent_payments: [],
            stats: { property_count: count, total_paid: '0.00', payment_count: 0 },
            portal_enabled: true, wizard_completed: wizard, trial_ends_at: '2026-12-14 00:00:00', trial_days_left: trialDays,
            provisioning: { state: 'ready' }, first_visit: false, billing, csrf_token: 'x'.repeat(64),
        },
    };
}
const bill = (count, over = {}) => ({
    price_per_property: '5.00',
    estimated_monthly: count === null ? null : (count * 5).toFixed(2),
    min_charge: '1.00',
    can_subscribe: count !== null && count > 0,
    blocked_code: count === null ? 'count_unavailable' : (count === 0 ? 'no_properties' : null),
    blocked_message: count === null ? 'We could not count your properties just now, so we cannot work out your bill. Please try again in a few minutes.'
        : (count === 0 ? 'There are no properties in your registry yet. Add your properties first, then subscribe: you are billed PHP 5.00 per property per month.' : null),
    ...over,
});
function subscription({ count, sub = null, trialDays = 10, grace = 0 }) {
    return {
        status: 'success',
        data: {
            subscription: sub, plan_details: { label: 'Community' }, tenant_plan: 'trial', tenant_status: 'active',
            trial_ends_at: '2026-12-14 00:00:00', trial_days_left: trialDays, setup_grace_days_left: grace,
            has_payment_method: false, payment_method: null,
            billing_options: [{ plan: 'community', billing_cycle: 'monthly', price_per_property: '5.00', currency: 'PHP', label: 'Community — Monthly' }],
            actual_property_count: count,
            pricing_breakdown: { rows: [], monthly_total: count === null ? '0.00' : (count * 5).toFixed(2), effective_per_property: '5.00' },
            billing: bill(count), linked_hoas: [],
        },
    };
}
const activeSub = {
    id: 1, plan: 'community', billing_cycle: 'monthly', status: 'active', amount: '1000.00', currency: 'PHP', trial_ends_at: null, setup_grace_ends_at: null,
    current_period_start: '2026-12-01 00:00:00', current_period_end: '2027-01-01 00:00:00', cancelled_at: null, days_remaining: 28, trial_days_left: 0,
    setup_grace_days_left: 0, free_days_left: 0, is_trial: false, max_linked_hoas: 5,
};

async function scenario(browser, base, name, { dash, subResp }) {
    console.log('\n── ' + name);
    const ctx = await browser.newContext({ viewport: { width: 1200, height: 900 } });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
    const calls = [];
    await page.route('**/php/api.php*', (route) => {
        const action = new URL(route.request().url()).searchParams.get('action');
        calls.push(action);
        const bodies = {
            get_dashboard: dash,
            get_subscription: subResp,
            get_payments: { status: 'success', data: { payments: [], total: 0 } },
            get_payment_methods: { status: 'success', data: { payment_methods: [] } },
            get_invoices: { status: 'success', data: { invoices: [], total: 0 } },
        };
        route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(bodies[action] ?? { status: 'success', data: {} }) });
    });
    return { ctx, page, errors, calls };
}
async function text(page, sel) { return (await page.locator(sel).first().innerText()).replace(/\s+/g, ' ').trim(); }

(async () => {
    const srv = await startServer();
    const base = 'http://127.0.0.1:' + srv.address().port;
    const browser = await chromium.launch();
    try {
        // 1. Trial, 200 properties: "200 properties × ₱5.00 = ₱1,000.00", subscribe enabled
        let s = await scenario(browser, base, 'Billing: trial, 200 properties', { dash: dashboard({ count: 200, billing: bill(200) }), subResp: subscription({ count: 200 }) });
        await s.page.goto(base + '/#billing');
        await s.page.waitForSelector('#btn-subscribe-now', { timeout: 8000 });
        let t = await text(s.page, '#billing-subscription-section');
        check(t.includes('₱5.00 per property per month'), '1.1 shows the rate: ₱5.00 per property per month', t.slice(0, 200));
        check(t.includes('₱1,000.00') && t.includes('200 properties × ₱5.00'), '1.2 shows 200 properties × ₱5.00 = ₱1,000.00 a month');
        check(t.includes('10 days left'), '1.3 shows the trial days left');
        check(!(await s.page.locator('#btn-subscribe-now').isDisabled()), '1.4 Subscribe is enabled');
        check((await text(s.page, '#btn-subscribe-now')).includes('₱1,000.00'), '1.5 the button says the amount');
        for (const bad of ['349', '₱4', '₱3', 'Quarterly', 'Annual', 'SWITCH2HOAPH', 'lock in your rate', '15 days', '999,999', 'MOST POPULAR', 'Migration']) {
            check(!t.includes(bad), `1.6 no "${bad}" on the billing page`);
        }
        check(await s.page.locator('.btn-cycle-sel, .btn-cycle-opt, #migration-code-input').count() === 0, '1.7 no cycle selector or promo-code box');
        check(s.errors.length === 0, '1.8 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 2. Trial, 0 properties: no invented minimum, cannot subscribe, says why
        s = await scenario(browser, base, 'Billing: trial, 0 properties', { dash: dashboard({ count: 0, billing: bill(0) }), subResp: subscription({ count: 0 }) });
        await s.page.goto(base + '/#billing');
        await s.page.waitForSelector('#btn-subscribe-now', { timeout: 8000 });
        t = await text(s.page, '#billing-subscription-section');
        check(t.includes('no properties in your registry yet'), '2.1 says the registry is empty');
        check(await s.page.locator('#btn-subscribe-now').isDisabled(), '2.2 Subscribe is disabled');
        check(!t.includes('₱5.00 a month') && !t.includes('1 property'), '2.3 does not pretend there is 1 property');
        check(s.errors.length === 0, '2.4 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 3. Count unreadable: no invented number
        s = await scenario(browser, base, 'Billing: count unavailable', { dash: dashboard({ count: null, billing: bill(null) }), subResp: subscription({ count: null }) });
        await s.page.goto(base + '/#billing');
        await s.page.waitForSelector('#btn-subscribe-now', { timeout: 8000 });
        t = await text(s.page, '#billing-subscription-section');
        check(t.includes('could not count your properties'), '3.1 says the count could not be read');
        check(await s.page.locator('#btn-subscribe-now').isDisabled(), '3.2 Subscribe is disabled');
        check(s.errors.length === 0, '3.3 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 4. Trial ended, in the 15-day grace, with a (trialing) subscription row
        const trialing = { ...activeSub, status: 'trialing', amount: '0.00', trial_ends_at: '2026-11-23 00:00:00', is_trial: true, days_remaining: 4, setup_grace_days_left: 4, trial_days_left: 0 };
        s = await scenario(browser, base, 'Billing: trial ended, 4 grace days, trialing subscription', { dash: dashboard({ count: 1, billing: bill(1), sub: trialing, trialDays: 0 }), subResp: subscription({ count: 1, sub: trialing, trialDays: 0, grace: 4 }) });
        await s.page.goto(base + '/#billing');
        await s.page.waitForSelector('#btn-subscribe-now', { timeout: 8000 });
        t = await text(s.page, '#billing-subscription-section');
        check(t.includes('Your free trial has ended') && t.includes('4 more days before access is paused'), '4.1 trial ended, grace days shown');
        check(t.includes('1 property × ₱5.00') && t.includes('₱5.00 a month'), '4.2 one property is 1 property × ₱5.00 = ₱5.00 (singular)');
        check(s.errors.length === 0, '4.3 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 5. Paying customer: active subscription view
        s = await scenario(browser, base, 'Billing: active subscription', { dash: dashboard({ count: 200, billing: bill(200), sub: activeSub, trialDays: 0 }), subResp: subscription({ count: 200, sub: activeSub, trialDays: 0 }) });
        await s.page.goto(base + '/#billing');
        await s.page.waitForSelector('#btn-cancel-sub', { timeout: 8000 });
        t = await text(s.page, '#billing-subscription-section');
        check(t.includes('Monthly') && t.includes('₱1,000.00 / mo') && t.includes('200 properties × ₱5.00'), '5.1 active view: Monthly, ₱1,000.00 / mo, 200 properties × ₱5.00', t.slice(0, 300));
        check(await s.page.locator('.btn-cycle-opt').count() === 0 && !t.includes('Change Billing Cycle'), '5.2 no billing-cycle switcher');
        check(!t.includes('migration credit') && !t.includes('349'), '5.3 no migration credit, no 349');
        check(s.errors.length === 0, '5.4 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 6. Dashboard
        s = await scenario(browser, base, 'Dashboard: trial, 200 properties', { dash: dashboard({ count: 200, billing: bill(200) }), subResp: subscription({ count: 200 }) });
        await s.page.goto(base + '/#dashboard');
        await s.page.waitForSelector('.dash-stat-card', { timeout: 8000 });
        t = await text(s.page, 'body');
        check(/properties\s*200\b/i.test(t), '6.1 dashboard shows the true count (200)', t.slice(0, 300));
        check(!t.includes('/ 999999') && !t.includes('999,999') && !t.includes('∞'), '6.2 no "/ 999999" cap display');
        check(t.includes('₱5.00') && t.includes('per property / mo'), '6.3 rate card shows ₱5.00 per property / mo');
        check(t.includes('After your trial, ₱5 per property per month'), '6.4 trial banner states the price');
        check(await s.page.locator('.property-usage-bar').count() === 0, '6.5 no property usage bar');
        check(s.errors.length === 0, '6.6 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        s = await scenario(browser, base, 'Dashboard: 0 properties', { dash: dashboard({ count: 0, billing: bill(0) }), subResp: subscription({ count: 0 }) });
        await s.page.goto(base + '/#dashboard');
        await s.page.waitForSelector('.dash-stat-card', { timeout: 8000 });
        t = await text(s.page, 'body');
        check(!/Properties\s*1\b/.test(t), '6.7 an empty registry does not show 1 property');
        check(s.errors.length === 0, '6.8 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // 7. The setup wizard is optional (HOAPH-16): the HOA system opens even if it was never run
        s = await scenario(browser, base, 'Dashboard: wizard never run', { dash: dashboard({ count: 12, billing: bill(12), wizard: false }), subResp: subscription({ count: 12 }) });
        await s.page.goto(base + '/#dashboard');
        await s.page.waitForSelector('.dash-stat-card', { timeout: 8000 });
        t = await text(s.page, 'body');
        check(t.includes('Open HOA System'), '7.1 "Open HOA System" is offered although the wizard was never run');
        check(t.includes('Finish setup (optional)'), '7.2 the wizard is offered as optional, not required');
        check(!t.includes('Complete Setup Wizard') && !t.includes('Finish the setup wizard to access'), '7.3 nothing says the wizard is needed to get in');
        check(s.errors.length === 0, '7.4 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();
    } finally {
        await browser.close();
        srv.close();
    }
    console.log(`\nResults: ${passed} passed, ${failed} failed`);
    if (failed) { failures.forEach((f) => console.log('  ✗ ' + f)); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
