'use strict';
/**
 * tests/e2e_sample_data_ui.js  (HOAPH-16, sample data)
 *
 * Runs the REAL dashboard sample-data card (app/js/modules/dashboard.js) in a real browser against a stubbed App
 * and API: nothing here touches a network, a server or anyone's HOA.
 *
 *   node tests/e2e_sample_data_ui.js
 *
 * Covers: the card is offered only to an empty HOA whose checklist is not dismissed; "Load sample data" posts once,
 * disables itself while it works, re-draws the dashboard and reports a failure with the server's message; while
 * sample data is on a banner offers removal; the removal dialog lists what goes, makes the officer tick a box before
 * records they added are removed too, and sends exactly the confirmation it was given; a blocker disables the
 * button; server text is always escaped.
 */
const path = require('node:path');
const { chromium } = require('playwright');

const DASH = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'dashboard.js');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

const SUMMARY = [
    { table: 'payments', label: 'Payments', sample: 22, attached: 2 },
    { table: 'owners', label: 'Homeowners', sample: 10, attached: 0 },
    { table: 'x', label: '<img src=x onerror="window.__xss=1">', sample: 1, attached: 0 },
];

async function setup(browser) {
    const page = await (await browser.newContext({ viewport: { width: 1000, height: 800 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="main-content"><div id="sample-data-card"></div></div></body></html>');
    await page.evaluate(() => {
        window.__calls = []; window.__notes = []; window.__rerenders = 0; window.__replies = {};
        window.bootstrap = { Modal: { getInstance: () => ({ hide() { document.getElementById('remove-sample-data-modal')?.remove(); } }) } };
        window.App = {
            _lastApiError: null,
            sanitizeHTML: (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
            async api(action, payload, method) {
                window.__calls.push({ action, payload, method });
                let r = window.__replies[action];
                if (r && r.__delay) { await new Promise((res) => setTimeout(res, r.__delay)); r = r.reply; }
                if (r && r.__null) { App._lastApiError = r.error; return null; }   // api() resolves null on an error status
                return r === undefined ? null : r;
            },
            showNotification(msg, type) { window.__notes.push({ msg, type }); },
            renderDashboard() { window.__rerenders++; return Promise.resolve(); },
            renderModal({ id, title, body, footer }) {
                document.getElementById(id)?.remove();
                const d = document.createElement('div');
                d.id = id; d.className = 'modal';
                d.innerHTML = '<div class="title">' + title + '</div><div class="body">' + body + '</div><div class="footer">' + footer + '</div>';
                document.body.appendChild(d);
            },
        };
    });
    await page.addScriptTag({ path: DASH });
    // dashboard.js defines the real renderDashboard; the card only needs to know it was asked to redraw.
    await page.evaluate(() => { App.renderDashboard = () => { window.__rerenders++; return Promise.resolve(); }; });
    return { page, errors };
}
const reset = (page, replies) => page.evaluate((r) => {
    window.__calls = []; window.__notes = []; window.__rerenders = 0; window.__replies = r; App._lastApiError = null;
    document.getElementById('remove-sample-data-modal')?.remove();
    document.getElementById('main-content').innerHTML = '<div id="sample-data-card"></div>';
}, replies);
const draw = (page) => page.evaluate(() => App.loadSampleDataCard());
const html = (page) => page.evaluate(() => document.getElementById('sample-data-card').innerHTML.trim());
const calls = (page, action) => page.evaluate((a) => window.__calls.filter((c) => c.action === a), action);

const EMPTY_HOA = { status: 'success', data: { loaded: false, can_load: true, blocked_reason: null, summary: [], attached_total: 0, blockers: [] } };
const ONBOARDING = (dismissed) => ({ status: 'success', data: { steps: [], completed: 0, total: 7, dismissed, all_done: false } });

(async () => {
    const browser = await chromium.launch();
    try {
        const { page, errors } = await setup(browser);

        console.log('\n── Who is offered the sample data');
        await reset(page, { get_sample_data_status: EMPTY_HOA, get_onboarding_progress: ONBOARDING(false) });
        await draw(page);
        check(await page.locator('#load-sample-data-btn').count() === 1, '1.1 an empty HOA is offered "Load sample data"');
        const offer = await page.locator('#sample-data-card').innerText();
        check(/SAMPLE/.test(offer) && /not billed/i.test(offer) && /one click/i.test(offer), '1.2 the offer says it is labelled SAMPLE, not billed and removable in one click', offer.slice(0, 160));

        await reset(page, { get_sample_data_status: { status: 'success', data: { ...EMPTY_HOA.data, can_load: false, blocked_reason: 'This HOA already has properties.' } }, get_onboarding_progress: ONBOARDING(false) });
        await draw(page);
        check(await html(page) === '', '1.3 an HOA that already has its own records sees nothing');

        await reset(page, { get_sample_data_status: EMPTY_HOA, get_onboarding_progress: ONBOARDING(true) });
        await draw(page);
        check(await html(page) === '', '1.4 an officer who dismissed the getting-started checklist is not nagged');

        await reset(page, { get_sample_data_status: null });
        await draw(page);
        check(await html(page) === '', '1.5 if the status cannot be read, nothing is drawn (and nothing throws)');

        console.log('\n── Loading');
        await reset(page, { get_sample_data_status: EMPTY_HOA, get_onboarding_progress: ONBOARDING(false),
            load_sample_data: { __delay: 150, reply: { status: 'success', message: 'Sample data loaded (80 records).' } } });
        await draw(page);
        await page.click('#load-sample-data-btn');
        check(await page.locator('#load-sample-data-btn').isDisabled(), '2.1 the button disables itself while loading (no double load)');
        await page.waitForFunction(() => window.__rerenders === 1);
        const load = await calls(page, 'load_sample_data');
        check(load.length === 1 && load[0].method === 'POST', '2.2 exactly one POST to load_sample_data');
        check((await page.evaluate(() => window.__notes))[0]?.type === 'success', '2.3 the officer is told it worked');
        check(await page.evaluate(() => window.__rerenders) === 1, '2.4 the dashboard is redrawn to show the data');

        await reset(page, { get_sample_data_status: EMPTY_HOA, get_onboarding_progress: ONBOARDING(false), load_sample_data: { __null: true, error: 'Sample data is already loaded.' } });
        await draw(page);
        await page.click('#load-sample-data-btn');
        await page.waitForFunction(() => window.__notes.length === 1);
        const note = (await page.evaluate(() => window.__notes))[0];
        check(note.type === 'danger' && note.msg === 'Sample data is already loaded.', '2.5 a refusal shows the server\'s own message', JSON.stringify(note));
        check(!(await page.locator('#load-sample-data-btn').isDisabled()) && await page.evaluate(() => window.__rerenders) === 0, '2.6 ...and the button works again, with no redraw');

        console.log('\n── Removing');
        const LOADED = (extra = {}) => ({ status: 'success', data: { loaded: true, can_load: false, summary: SUMMARY.map((s) => ({ ...s, attached: 0 })), attached_total: 0, blockers: [], ...extra } });
        await reset(page, { get_sample_data_status: LOADED() });
        await draw(page);
        check(/Sample data is on/.test(await html(page)) && await page.locator('#remove-sample-data-btn').count() === 1, '3.1 while sample data is on, a banner offers removal');
        check(await page.locator('#load-sample-data-btn').count() === 0, '3.2 ...and does not offer loading again');

        await page.click('#remove-sample-data-btn');
        check(await page.locator('#remove-sample-data-modal').count() === 1, '3.3 removal opens a dialog');
        const rows = await page.locator('#remove-sample-data-modal tbody tr').count();
        check(rows === 3 && /Payments/.test(await page.locator('#remove-sample-data-modal').innerText()), '3.4 the dialog lists each record type', String(rows));
        check(await page.locator('#remove-sample-attached').count() === 0, '3.5 with nothing added by the officer there is no extra box to tick');
        check(await page.evaluate(() => window.__xss) === undefined && await page.locator('#remove-sample-data-modal img').count() === 0, '3.6 text from the server is escaped (no injected element)');

        await page.evaluate(() => { window.__replies.remove_sample_data = { status: 'success', message: 'Sample data removed (70 records).' }; });
        await page.click('#confirm-remove-sample-btn');
        await page.waitForFunction(() => window.__rerenders === 1);
        const rm = await calls(page, 'remove_sample_data');
        check(rm.length === 1 && rm[0].payload.confirm === true && rm[0].payload.confirm_attached === false, '3.7 confirm sends confirm:true and confirm_attached:false', JSON.stringify(rm[0]?.payload));
        check(await page.locator('#remove-sample-data-modal').count() === 0, '3.8 the dialog closes');

        console.log('\n── Records the officer added while exploring');
        await reset(page, { get_sample_data_status: LOADED({ summary: SUMMARY, attached_total: 2 }), remove_sample_data: { status: 'success', message: 'Sample data removed.' } });
        await draw(page);
        await page.click('#remove-sample-data-btn');
        check(await page.locator('#remove-sample-attached').count() === 1 && /2<\/strong> record/.test(await page.locator('#remove-sample-data-modal .body').innerHTML()), '4.1 a checkbox names how many of their own records would go too');
        await page.click('#confirm-remove-sample-btn');
        check((await calls(page, 'remove_sample_data')).length === 0, '4.2 without ticking it, nothing is sent');
        check((await page.evaluate(() => window.__notes))[0]?.type === 'warning', '4.3 ...and the officer is told why');
        await page.check('#remove-sample-attached');
        await page.click('#confirm-remove-sample-btn');
        await page.waitForFunction(() => window.__rerenders === 1);
        const rm2 = await calls(page, 'remove_sample_data');
        check(rm2.length === 1 && rm2[0].payload.confirm_attached === true, '4.4 ticking it sends confirm_attached:true');

        console.log('\n── Blocked removal');
        await reset(page, { get_sample_data_status: LOADED({ blockers: ['1 of your own property is still linked to a sample homeowner. Change the owner of it first, then remove the sample data.'] }) });
        await draw(page);
        await page.click('#remove-sample-data-btn');
        check(await page.locator('#confirm-remove-sample-btn').isDisabled(), '5.1 a blocker disables the Remove button');
        check(/still linked to a sample homeowner/.test(await page.locator('#remove-sample-data-modal .alert-danger').innerText()), '5.2 ...and the dialog says what to fix');

        check(errors.length === 0, '6.1 no script errors in the page', errors.join(' | '));
    } finally {
        await browser.close();
    }
    console.log(`\nResults: ${passed}/${passed + failed} passed`);
    if (failed) { console.log('\nFailures:'); failures.forEach((f) => console.log('  ✗ ' + f)); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
