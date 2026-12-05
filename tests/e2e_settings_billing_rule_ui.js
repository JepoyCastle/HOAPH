'use strict';
/**
 * tests/e2e_settings_billing_rule_ui.js  (HOAPH billing: "which month are dues billed for?")
 *
 * Runs the REAL app/js/modules/settings.js in a real browser against a stubbed App and a stubbed API. Nothing here
 * touches a network or a server.
 *
 *   node tests/e2e_settings_billing_rule_ui.js
 *
 * Covers: Settings > Billing and Fees shows the three rules in plain words with the saved one picked (the month after
 * when nothing is saved); the sentence under them says which month's dues are being billed today and follows the
 * choice; Save Dues and Fees sends the chosen rule; a plain admin sees the choice but cannot change it; an unknown
 * saved value is shown as the default rather than as nothing.
 */
const path = require('node:path');
const { chromium } = require('playwright');

const SETTINGS = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'settings.js');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

async function setup(browser, { saved, role = 'superadmin' } = {}) {
    const page = await (await browser.newContext({ viewport: { width: 1200, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="page"></div></body></html>');
    await page.evaluate(([theRole, savedRule]) => {
        window.__calls = [];
        window.bootstrap = { Modal: class { show() {} hide() {} static getInstance() { return null; } }, Tab: class {}, Tooltip: class {}, Toast: class {} };
        const base = {
            user: { role: theRole, username: 'tester' },
            settings: {},
            _lastApiError: null,
            isModuleEnabled: () => true,
            hasAccess: () => true,
            renderModuleDisabled() {}, renderAccessDenied() {},
            sanitizeHTML: (s) => String(s ?? ''),
            showNotification() {},
            notify: { success() {}, warning() {}, info() {}, async confirm() { return true; } },
            async api(action, payload, method) {
                window.__calls.push({ action, payload, method });
                if (action === 'get_settings') {
                    const s = {};
                    if (savedRule !== undefined) s.mod_billing_period_offset = savedRule;
                    return { status: 'success', settings: s };
                }
                if (action === 'save_settings') return { status: 'success', message: 'Settings saved.' };
                return { status: 'success', data: [] };
            },
        };
        // Everything else the big Settings page asks of App (tab loaders and so on) is a harmless no-op here.
        window.App = new Proxy(base, {
            get(t, k) {
                if (k in t) return t[k];
                if (typeof k === 'symbol' || k === 'then') return undefined;
                return function () { return Promise.resolve(); };
            },
            set(t, k, v) { t[k] = v; return true; },
        });
    }, [role, saved]);
    await page.addScriptTag({ path: SETTINGS });
    return { page, errors };
}

const render = (page) => page.evaluate(async () => { document.getElementById('page').innerHTML = ''; await App.renderSettings(document.getElementById('page')); });
const picked = (page) => page.evaluate(() => { const r = document.querySelector('input[name="billing_period_offset"]:checked'); return r ? r.value : null; });
const text = (page, sel) => page.evaluate((s) => { const el = document.querySelector(s); return el ? el.textContent.replace(/\s+/g, ' ').trim() : null; }, sel);

(async () => {
    const browser = await chromium.launch();
    try {
        // ── 1. nothing saved: the default, spelled out
        console.log('\n── Nothing saved yet');
        let { page, errors } = await setup(browser);
        await render(page);
        check(errors.length === 0, '1.0 the Settings page renders without a script error', errors.join(' | '));
        check(await page.locator('input[name="billing_period_offset"]').count() === 3, '1.1 three choices are offered');
        check(await picked(page) === 'prior', '1.2 the month after is picked when nothing is saved');
        const labels = await page.evaluate(() => Array.from(document.querySelectorAll('input[name="billing_period_offset"]')).map((r) => document.querySelector(`label[for="${r.id}"]`).textContent.replace(/\s+/g, ' ').trim()));
        check(labels.length === 3 && /month after.*November dues are billed in December/.test(labels[0]) && /Default/.test(labels[0]), '1.3 the month after says "November dues are billed in December" and is marked Default', labels[0]);
        check(/same month.*November dues are billed in November/.test(labels[1]), '1.4 the same month says "November dues are billed in November"', labels[1]);
        check(/month before.*November dues are billed in October/.test(labels[2]), '1.5 the month before says "November dues are billed in October"', labels[2]);
        check(await page.evaluate(() => Array.from(document.querySelectorAll('input[name="billing_period_offset"]')).every((r) => !r.disabled)), '1.6 a superadmin can change it');

        // ── 2. the live sentence
        console.log('\n── The sentence under the choices');
        const monthYear = (shift) => page.evaluate((s) => { const n = new Date(); return new Date(n.getFullYear(), n.getMonth() + s, 1).toLocaleString('en-US', { month: 'long', year: 'numeric' }); }, shift);
        const nowLabel = await monthYear(0);
        let sentence = await text(page, '#billing-rule-example');
        check(sentence === `Today is ${nowLabel}, so you are billing ${await monthYear(-1)} dues now.`, '2.1 the month after: names last month', sentence);
        await page.check('#billing_rule_current');
        sentence = await text(page, '#billing-rule-example');
        check(sentence === `Today is ${nowLabel}, so you are billing ${nowLabel} dues now.`, '2.2 the same month: names this month', sentence);
        await page.check('#billing_rule_advance');
        sentence = await text(page, '#billing-rule-example');
        check(sentence === `Today is ${nowLabel}, so you are billing ${await monthYear(1)} dues now.`, '2.3 the month before: names next month', sentence);

        // ── 3. saving sends the chosen rule
        console.log('\n── Save Dues and Fees');
        await page.click('#save-billing-general-btn');
        await page.waitForFunction(() => window.__calls.some((c) => c.action === 'save_settings'));
        let save = await page.evaluate(() => window.__calls.filter((c) => c.action === 'save_settings'));
        check(save.length === 1 && save[0].payload.mod_billing_period_offset === 'advance', '3.1 the chosen rule is in the save', JSON.stringify(save[0] && save[0].payload));
        check(save[0].payload.esoa_generation_mode === 'automatic' && 'prorate_first_month' in save[0].payload, '3.2 the other billing settings still travel with it');
        check(await page.evaluate(() => App.settings.mod_billing_period_offset) === 'advance', '3.3 the page now remembers the new rule');
        await page.close();

        // ── 4. a saved value is picked
        console.log('\n── Saved values');
        for (const rule of ['current', 'advance', 'prior']) {
            ({ page } = await setup(browser, { saved: rule }));
            await render(page);
            check(await picked(page) === rule, `4.1 saved "${rule}" is the one picked`);
            await page.close();
        }
        ({ page } = await setup(browser, { saved: 'garbage' }));
        await render(page);
        check(await picked(page) === 'prior', '4.2 an unknown saved value is shown as the default (the server treats it the same way)');
        await page.click('#save-billing-general-btn');
        await page.waitForFunction(() => window.__calls.some((c) => c.action === 'save_settings'));
        save = await page.evaluate(() => window.__calls.filter((c) => c.action === 'save_settings'));
        check(save[0].payload.mod_billing_period_offset === 'prior', '4.3 saving then writes a valid value, not the junk');
        await page.close();

        // ── 5. a plain admin
        console.log('\n── Not a superadmin');
        ({ page } = await setup(browser, { role: 'admin', saved: 'current' }));
        await render(page);
        check(await picked(page) === 'current', '5.1 a plain admin sees which rule is in force');
        check(await page.evaluate(() => Array.from(document.querySelectorAll('input[name="billing_period_offset"]')).every((r) => r.disabled)), '5.2 but cannot change it (the server only lets a superadmin)');
        await page.close();
    } finally {
        await browser.close();
    }
    console.log(`\nResults: ${passed} / ${passed + failed} passed`);
    if (failed) { console.log('FAILED:'); failures.forEach((f) => console.log('  - ' + f)); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(2); });
