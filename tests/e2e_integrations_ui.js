'use strict';
/**
 * tests/e2e_integrations_ui.js  (HOAPH-INT-SAVE)
 *
 * Runs the REAL integration cards from app/js/modules/settings.js in a real browser against a stubbed App and API.
 * Nothing here touches a network, a server or a payment provider.
 *
 *   node tests/e2e_integrations_ui.js
 *
 * Covers: Save with every required box blank and nothing stored says exactly what is missing, highlights and
 * focuses the box, and sends NO request; typing clears the highlight; a typed key is sent (blank boxes are not
 * erased client-side either); a server refusal shows the server's words instead of a bare "Save failed"; a partial
 * save warns what is still needed; with keys already stored a blank Save says there is nothing new; server text is
 * escaped.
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

const PAYMONGO = (over = {}) => ({
    key: 'paymongo', label: 'PayMongo', icon: 'credit-card-2-front', has_mode: true, mode: 'test', testable: true, docs_url: '', description: 'x',
    test: {},
    fields: [
        { name: 'public_key', label: 'Public Key', secret: false, optional: false, required: true, placeholder: 'pk_test_...', type: 'text', is_set: false, value: '' },
        { name: 'secret_key', label: 'Secret Key', secret: true, optional: false, required: true, placeholder: 'sk_test_...', type: 'text', is_set: false, last4: null, value: '' },
        { name: 'webhook_secret', label: 'Webhook Signing Secret', secret: true, optional: true, required: false, placeholder: 'whsk_...', type: 'text', is_set: false, last4: null, value: '' },
    ],
    ...over,
});

async function setup(browser) {
    const page = await (await browser.newContext({ viewport: { width: 1000, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="integrations-cards"></div></body></html>');
    await page.evaluate(() => {
        window.__calls = []; window.__notes = []; window.__replies = {}; window.__loads = 0;
        window.App = {
            _lastApiError: null,
            sanitizeHTML: (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),
            async api(action, payload, method) {
                window.__calls.push({ action, payload, method });
                const r = window.__replies[action];
                if (r && r.__null) { App._lastApiError = r.error; return null; }   // api() resolves null on an error status
                return r === undefined ? null : r;
            },
            showNotification(msg, type) { window.__notes.push({ msg, type }); },
            loadIntegrations() { window.__loads++; },
        };
    });
    await page.addScriptTag({ path: SETTINGS });
    // settings.js defines the real loadIntegrations; the save flow only needs to know it was asked to reload.
    await page.evaluate(() => { App.loadIntegrations = () => { window.__loads++; }; });
    return { page, errors };
}

const draw = (page, provider, replies) => page.evaluate(([p, r]) => {
    window.__calls = []; window.__notes = []; window.__loads = 0; window.__replies = r; App._lastApiError = null;
    const host = document.getElementById('integrations-cards');
    host.innerHTML = App.renderIntegrationCard(p);
    App.wireIntegrationCards();
}, [provider, replies]);
const status = (page) => page.locator('[data-int-status]').innerText();
const saveCalls = (page) => page.evaluate(() => window.__calls.filter((c) => c.action === 'save_integration'));

(async () => {
    const browser = await chromium.launch();
    try {
        const { page, errors } = await setup(browser);

        console.log('\n── An empty save');
        await draw(page, PAYMONGO(), {});
        await page.click('[data-int-save]');
        const s1 = await status(page);
        check(/Nothing was saved/.test(s1) && /Public Key/.test(s1) && /Secret Key/.test(s1) && !/Webhook/.test(s1), '1.1 says nothing was saved and names the two required boxes', s1);
        check(/PayMongo/.test(s1) && /test mode/.test(s1), '1.2 and names the provider and the mode', s1);
        check((await saveCalls(page)).length === 0, '1.3 no request is sent, so nothing can reach PayMongo or the server');
        check(await page.locator('#int-paymongo-public_key.is-invalid').count() === 1 && await page.locator('#int-paymongo-secret_key.is-invalid').count() === 1, '1.4 both required boxes are highlighted');
        check(await page.locator('#int-paymongo-webhook_secret.is-invalid').count() === 0, '1.5 the optional box is not');
        check(await page.evaluate(() => document.activeElement && document.activeElement.id) === 'int-paymongo-public_key', '1.6 focus moves to the first missing box');
        check(await page.locator('#int-paymongo-public_key').getAttribute('aria-invalid') === 'true', '1.7 and it is marked invalid for screen readers');
        check(await page.locator('[data-int-status]').getAttribute('role') === 'status', '1.8 the message sits in a status region');
        await page.fill('#int-paymongo-public_key', 'p');
        check(await page.locator('#int-paymongo-public_key.is-invalid').count() === 0, '1.9 typing clears the highlight on that box');
        check(await page.locator('#int-paymongo-secret_key.is-invalid').count() === 1, '1.10 and only that box');

        console.log('\n── Typing something');
        await draw(page, PAYMONGO(), { save_integration: { status: 'success', message: 'PayMongo settings saved. Still needed: Secret Key.', missing: ['secret_key'] } });
        await page.fill('#int-paymongo-public_key', ' pk_test_ABC ');
        await page.click('[data-int-save]');
        await page.waitForFunction(() => window.__notes.length > 0);
        const sent = await saveCalls(page);
        check(sent.length === 1 && sent[0].payload.provider === 'paymongo' && sent[0].payload.mode === 'test', '2.1 one save is sent for the typed key');
        check(sent[0].payload.fields.public_key === ' pk_test_ABC ' && !('secret_key' in sent[0].payload.fields), '2.2 the typed key goes, the untouched secret box is not sent at all');
        const notes = await page.evaluate(() => window.__notes);
        check(notes.length === 1 && notes[0].type === 'warning' && /Still needed: Secret Key/.test(notes[0].msg), '2.3 a partial save warns what is still needed instead of a plain success', JSON.stringify(notes));
        check(await page.evaluate(() => window.__loads) === 1, '2.4 the cards reload to show the new state');

        console.log('\n── A refusal from the server');
        await draw(page, PAYMONGO(), { save_integration: { __null: true, error: 'Nothing was saved. Enter the Public Key and the Secret Key for PayMongo (live mode) first.' } });
        await page.fill('#int-paymongo-secret_key', 'sk_test_X');
        await page.click('[data-int-save]');
        await page.waitForFunction(() => document.querySelector('[data-int-status]').textContent.trim() !== '');
        const s3 = await status(page);
        check(/Nothing was saved/.test(s3) && /live mode/.test(s3) && !/^\s*Save failed\s*$/.test(s3), '3.1 the server\'s own words are shown, not a bare "Save failed"', s3);
        check(await page.locator('[data-int-save]').isEnabled(), '3.2 the Save button is usable again');

        await draw(page, PAYMONGO(), { save_integration: { __null: true, error: '<img src=x onerror="window.__xss=1">' } });
        await page.fill('#int-paymongo-secret_key', 'sk_test_X');
        await page.click('[data-int-save]');
        await page.waitForFunction(() => document.querySelector('[data-int-status]').textContent.trim() !== '');
        check(await page.evaluate(() => window.__xss) === undefined && await page.locator('[data-int-status] img').count() === 0, '3.3 server text is escaped');

        console.log('\n── Keys already stored');
        const STORED = PAYMONGO({ fields: PAYMONGO().fields.map((f) => (f.required ? { ...f, is_set: true, last4: '9876', value: f.secret ? '' : 'pk_test_ABC' } : f)) });
        await draw(page, STORED, {});
        await page.fill('#int-paymongo-public_key', '');
        await page.click('[data-int-save]');
        const s4 = await status(page);
        check(/Nothing to save/.test(s4) && !/Nothing was saved/.test(s4), '4.1 with both keys stored, a blank Save says there is nothing to save', s4);
        check((await saveCalls(page)).length === 0 && await page.locator('.is-invalid').count() === 0, '4.2 no request, and nothing is flagged as missing');
        await page.fill('#int-paymongo-secret_key', 'sk_test_NEWKEY');
        await draw(page, STORED, { save_integration: { status: 'success', message: 'PayMongo settings saved.', missing: [] } });
        await page.fill('#int-paymongo-secret_key', 'sk_test_NEWKEY');
        await page.click('[data-int-save]');
        await page.waitForFunction(() => window.__notes.length > 0);
        check((await page.evaluate(() => window.__notes[0])).type === 'success', '4.3 replacing a stored secret reports a plain success');

        console.log('\n── Other providers are untouched');
        const SMTP = {
            key: 'smtp', label: 'Email (SMTP)', icon: 'envelope-at', has_mode: false, mode: '', testable: true, docs_url: '', description: 'x', test: {},
            fields: [{ name: 'smtp_host', label: 'SMTP Host', secret: false, optional: false, required: false, placeholder: '', type: 'text', is_set: true, value: 'smtp.example.test' }],
        };
        await draw(page, SMTP, { save_integration: { status: 'success', message: 'Email (SMTP) settings saved.', missing: [] } });
        await page.click('[data-int-save]');
        await page.waitForFunction(() => window.__notes.length > 0);
        check((await saveCalls(page)).length === 1, '5.1 a provider with no required boxes saves as before');

        check(errors.length === 0, '6.1 no script errors', errors.join('; '));
    } finally {
        await browser.close();
    }
    console.log('\n══════════════════════════════════════════');
    console.log(`Results: ${passed} / ${passed + failed} passed`);
    if (failed) { console.log('FAILURES:\n - ' + failures.join('\n - ')); process.exit(1); }
})();
