'use strict';
/**
 * tests/e2e_admin_shell_ui.js  (Batch 3: default logo, accessibility names, sidebar drawer, Properties list)
 *
 * Loads the REAL app/js/app.js (minus the final `App.init();`, so nothing boots or calls a server) and the real
 * properties.js into a real browser, draws the real header + sidebar, and checks them. Nothing here touches a
 * network, a server or anyone's HOA.
 *
 *   node tests/e2e_admin_shell_ui.js
 *
 * Covers: the shield logo is the default mark (and really loads); every control in the header and sidebar has an
 * accessible name; the collapsed rail keeps names; on a phone the closed menu drawer is out of the tab order and
 * the menu button reports open/closed; Escape closes the drawer; group headings work from the keyboard; the
 * "Showing x to y" line counts lots, not block headings; a failed or unreadable Properties request shows an error
 * with Try again instead of the empty-registry screen; receipt links are named and escaped.
 */
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const APP_DIR = path.resolve(__dirname, '..', 'app');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

// app.js ends with `App.init();`, which would boot the whole SPA. Everything above it is what we want to test.
const appSource = fs.readFileSync(path.join(APP_DIR, 'js', 'app.js'), 'utf8').replace(/\n\s*App\.init\(\);\s*$/, '\n');
if (/App\.init\(\);\s*$/.test(appSource)) throw new Error('could not strip the trailing App.init() from app.js');

const STUB_USER = { first_name: 'Jane', last_name: 'Doe', role: 'superadmin', avatar: '' };

async function boot(browser, viewport) {
    const ctx = await browser.newContext({ viewport });
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    // A real (fake-host) origin, so localStorage works and `img/brand/...` resolves to the real app folder:
    // the host is answered from disk and never leaves this machine.
    await page.route('http://app.test/**', async (route) => {
        const rel = decodeURIComponent(new URL(route.request().url()).pathname.replace(/^\//, ''));
        if (rel === '') return route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><html><head></head><body><div id="app-container"></div></body></html>' });
        const file = path.join(APP_DIR, rel);
        if (!file.startsWith(APP_DIR) || !fs.existsSync(file)) return route.fulfill({ status: 404, body: 'not found' });
        return route.fulfill({ status: 200, path: file });
    });
    await page.goto('http://app.test/');
    await page.addStyleTag({ content: '.d-none{display:none!important}' });   // Bootstrap is not loaded here
    await page.addScriptTag({ content: appSource });
    await page.addScriptTag({ path: path.join(APP_DIR, 'js', 'modules', 'properties.js') });
    await page.evaluate((user) => {
        App.user = user;
        App.settings = { company_name: 'Sunrise HOA' };
        App.hasRoleAccess = () => true;
        App.isModuleEnabled = () => true;
        App.hasAccess = () => true;
        window.__apiCalls = [];
        window.__apiReply = {};
        App.api = async (action) => {
            window.__apiCalls.push(action);
            const r = window.__apiReply[action];
            if (r && r.__null) { App._lastApiError = r.error || null; return null; }
            return r === undefined ? null : r;
        };
    }, STUB_USER);
    return { page, errors };
}

const drawShell = (page) => page.evaluate(() => {
    const host = document.getElementById('app-container');
    host.innerHTML = App.renderLayout();
    App.applySidebarState();
});

// Accessible name, by the standard order: aria-labelledby/aria-label, text content (minus aria-hidden), img alt, title.
const NAMELESS = () => {
    const nameOf = (el) => {
        const lab = el.getAttribute('aria-label');
        if (lab && lab.trim()) return lab.trim();
        let t = '';
        const walk = (n) => {
            if (n.nodeType === 3) { t += n.textContent; return; }
            if (n.nodeType !== 1 || n.getAttribute('aria-hidden') === 'true') return;
            if (n.tagName === 'IMG' && n.getAttribute('alt')) t += n.getAttribute('alt');
            n.childNodes.forEach(walk);
        };
        el.childNodes.forEach(walk);
        if (t.trim()) return t.trim();
        const title = el.getAttribute('title');
        return title && title.trim() ? title.trim() : '';
    };
    const scope = document.querySelectorAll('header.header button, header.header a[href], header.header [role=button], #app-sidebar a[href], #app-sidebar [role=button], #notification-panel button, #global-search-overlay button');
    return Array.from(scope).filter((el) => !nameOf(el)).map((el) => el.id || el.className || el.tagName);
};

(async () => {
    const browser = await chromium.launch();
    try {
        // ─── desktop ───
        const { page, errors } = await boot(browser, { width: 1280, height: 800 });
        await drawShell(page);

        console.log('\n── Default logo');
        await page.waitForFunction(() => { const i = document.querySelector('header .navbar-brand img.logo'); return i && i.complete; });
        const logo = await page.evaluate(() => {
            const img = document.querySelector('header .navbar-brand img.logo');
            return img ? { src: img.getAttribute('src'), w: img.naturalWidth } : null;
        });
        check(!!logo && /img\/brand\/hoaph-icon-128\.png$/.test(logo.src), '1.1 an HOA with no logo gets the HOA PH shield in the header', JSON.stringify(logo));
        check(!!logo && logo.w > 0, '1.2 and the image file really loads (not a broken link)', JSON.stringify(logo));
        check(await page.locator('header .header-avatar-initials').count() === 1 && await page.locator('header .navbar-brand .header-avatar-initials').count() === 0, '1.3 the old two-letter initials mark is gone from the brand area');
        const own = await page.evaluate(() => { App.settings.logo = 'uploads/my-hoa.png'; return App._brandMarkHtml('x'); });
        check(/uploads\/my-hoa\.png/.test(own), '1.4 an HOA that uploaded its own logo still shows it');
        const demo = await page.evaluate(() => { App.settings.logo = 'https://demo.hoaph.site/uploads/logo.png'; return App._brandMarkHtml('x'); });
        check(/hoaph-icon-128/.test(demo), '1.5 the old demo-site logo path counts as "no logo"');
        await page.evaluate(() => { App.settings.logo = ''; App.renderLogin(); });
        check(await page.locator('.login-left img[src$="hoaph-icon-128.png"]').count() === 1, '1.6 the login panel shows the same default');

        console.log('\n── Accessible names');
        await drawShell(page);
        const nameless = await page.evaluate(NAMELESS);
        check(nameless.length === 0, '2.1 every control in the header, sidebar and notification panel has a name', nameless.join(' | '));
        check(await page.locator('#user-menu-toggle').getAttribute('aria-label') === 'Account menu: Jane Doe', '2.2 the user menu says what it is and whose');
        check(await page.locator('#app-sidebar').getAttribute('aria-label') === 'Main navigation', '2.3 the sidebar is a labelled navigation region');
        check(await page.locator('#notif-clear-all-btn').getAttribute('aria-label') === 'Clear all notifications' && await page.locator('#notification-refresh-btn').getAttribute('aria-label') === 'Refresh notifications', '2.4 the notification panel buttons are named');
        // Collapsed rail: the visible text is hidden by CSS, the names must survive.
        await page.addStyleTag({ path: path.join(APP_DIR, 'css', 'shell.css') });
        await page.evaluate(() => document.body.classList.add('sidebar-collapsed'));
        check((await page.evaluate(NAMELESS)).length === 0, '2.5 in the collapsed icon rail every link and group heading still has a name');
        const heads = await page.evaluate(() => Array.from(document.querySelectorAll('.sidebar-group-toggle')).map((h) => h.getAttribute('aria-label')));
        check(heads.length > 0 && heads.every((h) => h && h.length > 0), '2.6 group headings carry their group name', heads.join(','));

        console.log('\n── Group headings from the keyboard');
        await page.evaluate(() => { document.body.classList.remove('sidebar-collapsed'); App.attachEventListeners && 0; App.attachShellKeyboardAndResize(); });
        const g = page.locator('.sidebar-group-toggle').first();
        check(await g.getAttribute('role') === 'button' && await g.getAttribute('tabindex') === '0', '3.1 a group heading is reachable and announced as a button');
        const before = await g.getAttribute('aria-expanded');
        await g.focus();
        await page.keyboard.press('Enter');
        const after = await g.getAttribute('aria-expanded');
        check(before !== after && (await g.getAttribute('class')).includes('collapsed') === (after === 'false'), '3.2 Enter opens or closes the group and aria-expanded follows', before + ' -> ' + after);
        await page.keyboard.press('Space');
        check(await g.getAttribute('aria-expanded') === before, '3.3 Space toggles it back');
        const controls = await g.getAttribute('aria-controls');
        check(!!controls && await page.locator('#' + controls).count() === 1, '3.4 aria-controls points at the real list', controls);
        check(errors.length === 0, '3.5 no script errors on the desktop shell', errors.join('; '));
        await page.context().close();

        // ─── phone ───
        const { page: ph, errors: perr } = await boot(browser, { width: 420, height: 800 });
        await drawShell(ph);
        await ph.addStyleTag({ path: path.join(APP_DIR, 'css', 'style.css') });
        await ph.evaluate(() => { App.attachEventListeners(); App.attachShellKeyboardAndResize(); });
        const state = () => ph.evaluate(() => ({
            collapsed: document.body.classList.contains('sidebar-collapsed'),
            inert: document.getElementById('app-sidebar').hasAttribute('inert'),
            hidden: document.getElementById('app-sidebar').getAttribute('aria-hidden'),
            expanded: document.getElementById('sidebar-toggle-btn').getAttribute('aria-expanded'),
        }));
        console.log('\n── Phone drawer');
        let s = await state();
        check(s.collapsed && s.inert && s.hidden === 'true' && s.expanded === 'false', '4.1 closed: the drawer is inert and hidden from assistive tech, the menu button says collapsed', JSON.stringify(s));
        await ph.keyboard.press('Tab');
        await ph.keyboard.press('Tab');
        const focusInSidebar = await ph.evaluate(() => !!document.activeElement.closest('#app-sidebar'));
        check(!focusInSidebar, '4.2 tabbing never lands on a link in the closed drawer');
        await ph.click('#sidebar-toggle-btn');
        s = await state();
        check(!s.collapsed && !s.inert && s.hidden === null && s.expanded === 'true', '4.3 open: links are reachable and the button says expanded', JSON.stringify(s));
        await ph.keyboard.press('Escape');
        s = await state();
        check(s.collapsed && s.inert && s.expanded === 'false', '4.4 Escape closes the drawer', JSON.stringify(s));
        check(await ph.evaluate(() => document.activeElement && document.activeElement.id) === 'sidebar-toggle-btn', '4.5 and puts focus back on the menu button');
        await ph.setViewportSize({ width: 1280, height: 800 });
        await ph.evaluate(() => { document.body.classList.remove('sidebar-collapsed'); App._syncSidebarA11y(); });
        s = await state();
        check(!s.inert && s.hidden === null, '4.6 on a wide screen the sidebar is never inert', JSON.stringify(s));
        check(perr.length === 0, '4.7 no script errors on the phone shell', perr.join('; '));
        await ph.context().close();

        // ─── table summary + Properties ───
        const { page: pg, errors: gerr } = await boot(browser, { width: 1280, height: 800 });
        console.log('\n── "Showing x to y of N"');
        const sum = (items, start, size, all) => pg.evaluate(([i, s, z, a]) => App.pageRangeSummary(i, s, z, a), [items, start, size, all]);
        const H = (n) => ({ _isGroupHeader: true, _groupName: 'Block ' + n });
        const R = (id) => ({ id });
        check(await sum([H(5), R(1)], 0, 20, false) === 'Showing 1 to 1 of 1', '5.1 one block heading + one lot is "1 to 1 of 1", not "1 to 2 of 2"');
        check(await sum([H(5), R(1), R(2), H(6), R(3)], 0, 20, false) === 'Showing 1 to 3 of 3', '5.2 several blocks count lots only');
        check(await sum([H(5), R(1), R(2), H(6), R(3)], 0, 20, true) === 'Showing all 3 rows', '5.3 "all rows" counts lots only');
        check(await sum([H(5), R(1), R(2), H(6), R(3), R(4)], 3, 3, false) === 'Showing 3 to 4 of 4', '5.4 page 2 starts at the right lot number', await sum([H(5), R(1), R(2), H(6), R(3), R(4)], 3, 3, false));
        check(await sum([H(5), H(6)], 0, 20, false) === 'No records found', '5.5 headings alone are "No records found"');
        check(await sum([], 0, 20, false) === 'No records found', '5.6 an empty list is "No records found"');
        check(await sum([R(1), R(2), R(3)], 0, 2, false) === 'Showing 1 to 2 of 3', '5.7 a plain list (no headings) is unchanged');
        const appSrcText = fs.readFileSync(path.join(APP_DIR, 'js', 'app.js'), 'utf8');
        check(appSrcText.includes("'#pagination-info').textContent = this.pageRangeSummary(filteredData") && !appSrcText.includes('Showing ${startIndex + 1} to'), '5.9 the table actually uses the helper (the old count is gone from updateTableView)');
        check(appSrcText.includes("if (type === 'properties') filteredData = this.dropEmptyGroupHeaders(filteredData)"), '5.10 and the Properties list drops empty block headings after a search');
        const dropped = await pg.evaluate(([a]) => App.dropEmptyGroupHeaders(a).map((x) => x._groupName || x.id), [[H(5), R(1), H(6), H(7), R(2), H(8)]]);
        check(JSON.stringify(dropped) === JSON.stringify(['Block 5', 1, 'Block 7', 2]), '5.8 a heading with no lot left under it is dropped', JSON.stringify(dropped));

        console.log('\n── A failed Properties request');
        const container = () => pg.evaluate(() => { document.getElementById('app-container').innerHTML = '<main id="m"></main>'; });
        await container();
        await pg.evaluate(() => { window.__apiReply = { get_properties: { __null: true, error: 'Database is busy' }, get_payment_behavior: { status: 'success', data: {} } }; });
        await pg.evaluate(() => App.renderPropertiesPage(document.getElementById('m')));
        let txt = await pg.locator('#m').innerText();
        check(/could not be loaded/i.test(txt) && /Database is busy/.test(txt), '6.1 an error status shows an error with the server\'s reason', txt.slice(0, 120));
        check(await pg.locator('#m #prop-empty-state').count() === 0 && !/no properties/i.test(txt), '6.2 and never the empty-registry screen');
        check(await pg.locator('#prop-load-retry').count() === 1, '6.3 with a Try again button');
        await pg.evaluate(() => { window.__apiCalls.length = 0; });
        await pg.click('#prop-load-retry');
        check((await pg.evaluate(() => window.__apiCalls)).includes('get_properties'), '6.4 Try again asks the server again');

        // A raw Response (api() returns this when the server answers something that is not JSON) must not read as zero lots.
        await pg.evaluate(() => { window.__apiReply = { get_properties: { ok: true, status: 200, __raw: true }, get_payment_behavior: { status: 'success', data: {} } }; });
        await pg.evaluate(() => App.renderPropertiesPage(document.getElementById('m')));
        txt = await pg.locator('#m').innerText();
        check(/could not be loaded/i.test(txt) && /could not read/i.test(txt) && await pg.locator('#m #prop-empty-state').count() === 0, '6.5 an unreadable (non-JSON) reply is an error, not "no lots"', txt.slice(0, 120));
        const okShape = await pg.evaluate(() => [App._propertiesPayloadOk(null), App._propertiesPayloadOk({}), App._propertiesPayloadOk({ data: [] }), App._propertiesPayloadOk({ data: [{ id: 1 }] }), App._propertiesPayloadOk('x')]);
        check(JSON.stringify(okShape) === '[false,false,true,true,false]', '6.6 only an object carrying a lot list counts as a real reply (an empty list is real)', JSON.stringify(okShape));
        await pg.evaluate(() => { window.__apiReply = { get_properties: { __null: true, error: '<img src=x onerror="window.__xss=1">' } }; });
        await pg.evaluate(() => App.renderPropertiesPage(document.getElementById('m')));
        check(await pg.evaluate(() => window.__xss) === undefined && await pg.locator('#m img').count() === 0, '6.7 the server text is escaped');

        console.log('\n── Receipt links');
        const src = fs.readFileSync(path.join(APP_DIR, 'js', 'modules', 'properties.js'), 'utf8');
        const buttons = src.match(/<button type="button" class="btn btn-link btn-sm p-0 prop-receipt-btn"[^`]*?<\/button>/g) || [];
        check(buttons.length === 2, '7.1 both receipt link templates are present', String(buttons.length));
        check(buttons.every((b) => /aria-label="Open /.test(b) && /sanitizeHTML\(String\((pay|p)\.or_number/.test(b)), '7.2 each is named ("Open receipt ...") and escapes the receipt number');
        check(buttons.every((b) => /aria-hidden="true">\$\{rType\}/.test(b)), '7.3 the OR/AR badge is not read out twice');

        check(gerr.length === 0, '8.1 no script errors in the Properties checks', gerr.join('; '));
        await pg.context().close();
    } finally {
        await browser.close();
    }
    console.log('\n══════════════════════════════════════════');
    console.log(`Results: ${passed} / ${passed + failed} passed`);
    if (failed) { console.log('FAILURES:\n - ' + failures.join('\n - ')); process.exit(1); }
})();
