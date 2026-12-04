'use strict';
/**
 * tests/e2e_signup_ui.js  (HOAPH-19, 20, 22)
 *
 * Drives the REAL sign-up screens (index.html + js/saas_app.js + js/saas_wizard.js) in a real browser against a
 * mocked API: nothing here touches the network (apart from the CDN stylesheets the page itself loads), a
 * server or anyone's account.
 *
 *   node tests/e2e_signup_ui.js
 *
 * Covers: register form errors (focus on the first one, distinct empty-confirm message, the eye button staying
 * inside its field, errors clearing as you type, an eye on the confirm field), the cookie banner never covering
 * the submit button, long addresses on the Check Your Email card, "Wrong email? Change it", and the wizard's
 * inline field errors, sticky footer and step indicator at 400px.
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
            let p = decodeURIComponent(new URL(req.url, 'http://x').pathname);
            if (p === '/') p = '/index.html';
            const file = path.join(ROOT, p);
            if (!file.startsWith(ROOT) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.statusCode = 404; res.end('nf'); return; }
            res.setHeader('Content-Type', MIME[path.extname(file)] || 'application/octet-stream');
            fs.createReadStream(file).pipe(res);
        });
        srv.listen(0, '127.0.0.1', () => resolve(srv));
    });
}

const LONG_EMAIL = 'maria.santos.the.treasurer+riverside-village-hoa-2026@very-long-subdomain-name.example-organization.org.ph';
const dash = () => ({
    status: 'success',
    data: {
        user: { id: 1, full_name: 'QA Probe', email: 'probe@example.test', role: 'owner' },
        tenant: { id: 1, hoa_name: 'Probe HOA', slug: 'probe', plan: 'trial', status: 'active', instance_url: 'https://probe.hoaph.site', created_at: '2026-12-01 00:00:00', admin_login: 'probe@example.test' },
        subscription_summary: null, recent_invoices: [], recent_payments: [], stats: { property_count: 0, total_paid: '0.00', payment_count: 0 },
        portal_enabled: true, wizard_completed: false, trial_ends_at: '2026-12-14 00:00:00', trial_days_left: 10, setup_grace_days_left: 0,
        provisioning: { state: 'ready' }, first_visit: true, billing: null, csrf_token: 'x'.repeat(64),
    },
});

async function open(browser, base, { width = 1200, height = 900, hash = '#register', api = {} } = {}) {
    const ctx = await browser.newContext({ viewport: { width, height } });
    const page = await ctx.newPage();
    const errors = [];
    const calls = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
    await page.route('**/php/api.php*', (route) => {
        const action = new URL(route.request().url()).searchParams.get('action');
        let body = null;
        try { body = route.request().postDataJSON(); } catch { /* GET */ }
        calls.push({ action, body });
        const reply = api[action] ?? { status: 'error', message: 'unmocked ' + action };
        route.fulfill({ status: reply.status === 'error' && action === 'get_dashboard' ? 401 : 200, contentType: 'application/json', body: JSON.stringify(reply) });
    });
    await page.goto(base + '/' + hash);
    return { ctx, page, errors, calls };
}
const active = (page) => page.evaluate(() => document.activeElement && document.activeElement.id);

(async () => {
    const srv = await startServer();
    const base = 'http://127.0.0.1:' + srv.address().port;
    const browser = await chromium.launch();
    try {
        // ── 1. Register: errors ──────────────────────────────────────────────
        console.log('\n── Register form errors');
        let s = await open(browser, base);
        const { page } = s;
        await page.waitForSelector('#register-form');
        await page.click('#reg-submit');
        check(await active(page) === 'reg-hoa-name', '1.1 the cursor lands in the FIRST field with a problem', String(await active(page)));
        check(await page.locator('#register-form .is-invalid').count() >= 5, '1.2 every missing field is marked');

        await page.fill('#reg-hoa-name', 'Riverside Village HOA');
        await page.fill('#reg-full-name', 'Juan dela Cruz');
        await page.fill('#reg-email', 'juan@example.test');
        await page.fill('#reg-password', 'LongEnough123!');
        await page.click('#reg-submit');
        const confirmMsg = await page.locator('#reg-confirm').evaluate((el) => (el.closest('.input-group') || el).nextElementSibling?.textContent.trim());
        check(confirmMsg === 'Please repeat your password.', '1.3 an EMPTY confirm says "Please repeat your password."', String(confirmMsg));
        check(await active(page) === 'reg-confirm', '1.4 ...and the cursor goes there', String(await active(page)));

        await page.fill('#reg-confirm', 'different');
        await page.click('#reg-submit');
        const mismatch = await page.locator('#reg-confirm').evaluate((el) => (el.closest('.input-group') || el).nextElementSibling?.textContent.trim());
        check(mismatch === 'Passwords do not match.', '1.5 a MISMATCH says "Passwords do not match."', String(mismatch));

        // the eye button stays attached to its field while the field is invalid
        const geo = await page.evaluate(() => {
            const i = document.getElementById('reg-confirm').getBoundingClientRect();
            const b = document.getElementById('toggle-reg-confirm').getBoundingClientRect();
            const g = document.getElementById('reg-confirm').closest('.input-group');
            return { sameRow: Math.abs(i.top - b.top) < 6, inGroup: !!g, feedbackAfterGroup: g.nextElementSibling?.classList.contains('invalid-feedback'),
                     feedbackVisible: getComputedStyle(g.nextElementSibling).display !== 'none', btnRight: b.left >= i.right - 2 };
        });
        check(geo.inGroup && geo.sameRow && geo.btnRight, '1.6 the eye button stays on the same row, to the right of the invalid field', JSON.stringify(geo));
        check(geo.feedbackAfterGroup && geo.feedbackVisible, '1.7 the message sits under the whole group and is visible');

        // errors clear as you type, and only for the field being typed in
        await page.fill('#reg-hoa-name', '');
        await page.click('#reg-submit');
        check(await page.locator('#reg-hoa-name.is-invalid').count() === 1, '1.8 (set-up) the name field is marked again');
        await page.fill('#reg-hoa-name', 'Riverside Village HOA');
        check(await page.locator('#reg-hoa-name.is-invalid').count() === 0, '1.9 typing in a field clears ITS error at once');
        check(await page.locator('#reg-confirm.is-invalid').count() === 1, '1.10 ...and leaves the other fields\' errors alone');

        // eye toggles on both password fields
        await page.click('#toggle-reg-confirm');
        check(await page.locator('#reg-confirm').getAttribute('type') === 'text', '1.11 the confirm field has its own eye toggle');
        check(await page.locator('#reg-password').getAttribute('type') === 'password', '1.12 ...and it does not reveal the other field');
        await page.click('#toggle-reg-pass');
        check(await page.locator('#reg-password').getAttribute('type') === 'text', '1.13 the password eye still works');
        check(s.errors.length === 0, '1.14 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // ── 2. The cookie banner never sits on the submit button ─────────────
        console.log('\n── Cookie banner');
        for (const [w, h] of [[390, 700], [1200, 700]]) {
            s = await open(browser, base, { width: w, height: h });
            await s.page.waitForSelector('#saas-cookie-banner');
            check(await s.page.evaluate(() => document.body.classList.contains('has-cookie-banner')), `2.1 (${w}px) the page knows the banner is up`);
            await s.page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
            await s.page.waitForTimeout(300);
            const hit = await s.page.evaluate(() => {
                const pick = (sel) => { const el = document.querySelector(sel); const r = el.getBoundingClientRect(); const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!top && (top === el || el.contains(top)); };
                return { submit: pick('#reg-submit'), login: pick('.saas-auth-card a[href="#login"], a[href="#login"].text-primary') };
            });
            check(hit.submit, `2.2 (${w}px) scrolled to the bottom, the submit button is not under the banner`);
            check(hit.login, `2.3 (${w}px) ...and neither is the "Log in" link`);
            await s.ctx.close();
        }

        // ── 3. Check Your Email: long addresses, and Wrong email? Change it ──
        console.log('\n── Check Your Email card');
        s = await open(browser, base, { width: 390, height: 800, api: { register: { status: 'success', message: 'ok', mail_sent: true, sender: 'HOA PH <no-reply@hoaph.site>', expires_in_hours: 24 } } });
        await s.page.waitForSelector('#register-form');
        await s.page.fill('#reg-hoa-name', 'Riverside Village HOA');
        await s.page.fill('#reg-full-name', 'Maria Santos');
        await s.page.fill('#reg-email', LONG_EMAIL);
        await s.page.fill('#reg-password', 'LongEnough123!');
        await s.page.fill('#reg-confirm', 'LongEnough123!');
        await s.page.check('#reg-accept-terms');
        await s.page.check('#reg-accept-privacy');
        await s.page.click('#reg-submit');
        await s.page.waitForSelector('#reg-wrong-email');
        const card = await s.page.evaluate(() => {
            const strong = [...document.querySelectorAll('strong')].find((e) => e.textContent.includes('@very-long-subdomain'));
            const r = strong.getBoundingClientRect();
            return { wraps: getComputedStyle(strong).overflowWrap, fits: document.documentElement.scrollWidth <= document.documentElement.clientWidth, right: r.right, vw: window.innerWidth };
        });
        check(card.wraps === 'anywhere' && card.fits && card.right <= card.vw, '3.1 a very long address wraps inside the card at 390px (no sideways scroll)', JSON.stringify(card));
        const text = await s.page.locator('.saas-auth-card, #saas-app').first().innerText();
        check(/24 hours/.test(text), '3.2 the card states the 24-hour expiry');

        await s.page.click('#reg-wrong-email');
        await s.page.waitForSelector('#register-form');
        check(await s.page.inputValue('#reg-hoa-name') === 'Riverside Village HOA' && await s.page.inputValue('#reg-full-name') === 'Maria Santos', '3.3 "Wrong email? Change it" brings the form back with the HOA and name filled in');
        check(await s.page.inputValue('#reg-email') === LONG_EMAIL && await active(s.page) === 'reg-email', '3.4 ...the address filled in and focused, ready to correct');
        check(await s.page.inputValue('#reg-password') === '' && await s.page.inputValue('#reg-confirm') === '', '3.5 ...and the passwords NOT kept');
        check(/replaced, not duplicated/.test(await s.page.locator('#register-form').evaluate((f) => f.parentElement.innerText)), '3.6 ...with a note that this corrects the first sign-up');
        await s.page.fill('#reg-email', 'maria@example.test');
        await s.page.fill('#reg-password', 'LongEnough123!');
        await s.page.fill('#reg-confirm', 'LongEnough123!');
        await s.page.check('#reg-accept-terms');
        await s.page.check('#reg-accept-privacy');
        await s.page.click('#reg-submit');
        await s.page.waitForSelector('#reg-wrong-email');
        const regs = s.calls.filter((c) => c.action === 'register');
        check(regs.length === 2 && regs[1].body.email === 'maria@example.test' && regs[1].body.hoa_name === 'Riverside Village HOA', '3.7 the corrected sign-up is sent with the new address');
        check(s.errors.length === 0, '3.8 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();

        // ── 4. Wizard step 1 at 400px ────────────────────────────────────────
        console.log('\n── Setup wizard, 400px');
        s = await open(browser, base, {
            width: 400, height: 700, hash: '#wizard',
            api: { get_dashboard: dash(), get_wizard: { status: 'success', data: { completed: false, step: 1, settings: { company_name: 'Probe HOA', hoa_contact_email: 'probe@example.test' } } } },
        });
        await s.page.waitForSelector('#wiz-company-name', { timeout: 10000 });
        const lay = await s.page.evaluate(() => {
            const st = document.getElementById('wizard-stepper').getBoundingClientRect();
            const nav = document.getElementById('wizard-nav');
            return { stepperH: st.height, fitsX: document.documentElement.scrollWidth <= document.documentElement.clientWidth, navSticky: getComputedStyle(nav).position === 'sticky',
                     navVisible: nav.getBoundingClientRect().bottom <= window.innerHeight + 1 };
        });
        check(lay.stepperH < 60, '4.1 the 10 step dots fit on ONE row at 400px', JSON.stringify(lay));
        check(lay.fitsX, '4.2 the wizard does not scroll sideways');
        check(lay.navSticky && lay.navVisible, '4.3 Save & Continue sits in a sticky footer, on screen without scrolling', JSON.stringify(lay));
        await s.page.fill('#wiz-company-name', '');
        await s.page.click('#wizard-next');
        const err = await s.page.evaluate(() => {
            const el = document.getElementById('wiz-company-name');
            return { invalid: el.classList.contains('is-invalid'), msg: el.nextElementSibling?.textContent.trim(), focused: document.activeElement === el };
        });
        check(err.invalid && /HOA \/ Subdivision name/.test(err.msg || '') && err.focused, '4.4 clearing the name marks THAT field, says why under it, and focuses it', JSON.stringify(err));
        await s.page.fill('#wiz-company-name', 'Riverside Village HOA');
        check(await s.page.locator('#wiz-company-name.is-invalid').count() === 0 && await s.page.locator('#wiz-inline-alert').count() === 0, '4.5 typing clears the field error and the banner');
        check(s.errors.length === 0, '4.6 no console or page errors', s.errors.join(' | '));
        await s.ctx.close();
    } finally {
        await browser.close();
        srv.close();
    }
    console.log(`\nResults: ${passed} passed, ${failed} failed`);
    if (failed) { failures.forEach((f) => console.log('  ✗ ' + f)); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(1); });
