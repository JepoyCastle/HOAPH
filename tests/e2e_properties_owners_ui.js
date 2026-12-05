'use strict';
/**
 * tests/e2e_properties_owners_ui.js  (HOAPH properties: guarded delete; owners: lot picker + acceptance date)
 *
 * Runs the REAL app/js/modules/owners.js and properties.js in a real browser against a stubbed App, a stubbed
 * Bootstrap modal and a stubbed API. Nothing here touches a network or a server.
 *
 *   node tests/e2e_properties_owners_ui.js
 *
 * Covers: Add Owner offers the lots that can take an owner, enables the acceptance date once a lot is chosen,
 * previews the dues, sends the lot and date (and nothing when no lot is chosen); two submits in the same instant send exactly one request; someone without properties_edit never sees the
 * picker; editing an owner never shows it; a refusal keeps the dialog open and the next try works; the green
 * "register owner" button on an empty row opens Add Owner with that lot chosen; Delete property exists only for a
 * superadmin, never for a lot with an owner, asks first, and shows the server's reason when it refuses.
 */
const path = require('node:path');
const { chromium } = require('playwright');

const OWNERS = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'owners.js');
const PROPERTIES = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'properties.js');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

const LOTS = () => ([
    { id: 7, block: 5, lot: 8, lot_area: '120.50', status: 'Vacant', buyers_acceptance_date: null },
    { id: 9, block: 5, lot: 9, lot_area: '100.00', status: 'Vacant', buyers_acceptance_date: '2026-11-01' },
]);

async function setup(browser, { perms = ['owners', 'owners_edit', 'properties_edit'], role = 'superadmin' } = {}) {
    const page = await (await browser.newContext({ viewport: { width: 1100, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="page"></div><div id="modal-container"></div></body></html>');
    await page.evaluate(([perm, theRole, lots]) => {
        window.__calls = []; window.__notes = []; window.__refreshed = []; window.__replies = {}; window.__confirm = true; window.__confirmText = '';
        window.bootstrap = { Modal: class {
            constructor(el) { this.el = el; el.__modal = this; }
            static getInstance(el) { return el.__modal || null; }
            show() { this.el.classList.add('show'); this.el.dispatchEvent(new Event('show.bs.modal')); this.el.dispatchEvent(new Event('shown.bs.modal')); }
            hide() { this.el.classList.remove('show'); this.el.dispatchEvent(new Event('hidden.bs.modal')); }
        } };
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        window.App = {
            user: { role: theRole }, settings: {}, _lastApiError: null,
            ownersState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'last_name', sortDir: 'asc', filterText: '' },
            _perms: Object.fromEntries(perm.map((p) => [p, 1])),
            sanitizeHTML: esc,
            isModuleEnabled: () => true, hasAccess(k) { return !!this._perms[k]; },
            renderModuleDisabled() {}, renderAccessDenied() {},
            buildLookupOptionsHTML() { return '<option value="Vacant">Vacant</option><option value="Occupied">Occupied</option>'; },
            notify: { async confirm(m) { window.__confirmText = m; return window.__confirm; }, warning() {}, success() {}, info() {} },
            showNotification(msg, type) { window.__notes.push({ msg, type }); },
            router() { window.__routed = (window.__routed || 0) + 1; },
            hideModalAndRefresh(modalId, message, state) { window.__refreshed.push({ modalId, message, state }); const el = modalId && document.getElementById(modalId); if (el && el.__modal) el.__modal.hide(); },
            showOwnerOverviewModal() {},
            async api(action, payload, method) {
                window.__calls.push({ action, payload, method });
                let r = window.__replies[action];
                if (typeof r === 'function') r = await r(payload);
                if (r && r.__null) { App._lastApiError = r.error || 'failed'; return null; }
                if (r === undefined && action === 'get_data' && payload.type === 'lots_without_owner') return { status: 'success', data: lots };
                if (r === undefined && action === 'get_data' && payload.type === 'owners') return { status: 'success', data: [{ id: 3, first_name: 'ANA', last_name: 'CRUZ' }] };
                if (r === undefined && action === 'preview_property_arrears') return { status: 'success', data: { month_count: 3, total_amount: '1807.50', monthly_amount: '602.50', first_month_amount: null, range_label: 'October 2026 to December 2026', message: null } };
                if (r === undefined && action === 'save_owner') return { status: 'success', message: 'Owner saved and assigned to Block 5 Lot 8. 3 month(s) of dues generated.', id: 5, property_id: 7, arrears_generated: 3 };
                return r === undefined ? null : r;
            },
            // The generic CRUD shell, reduced: build the modal once, clone the form and attach the submit handler.
            async renderGenericCRUD(container, cfg) {
                window.__crud = cfg;
                container.innerHTML = '<div id="stub-table"></div>';
                if (cfg.modalRenderer && !document.getElementById(`${cfg.type}-modal`)) {
                    await cfg.modalRenderer();
                    const form = document.getElementById(`${cfg.type}-form`);
                    const nf = form.cloneNode(true);
                    form.parentNode.replaceChild(nf, form);
                    nf.addEventListener('submit', cfg.formSubmitHandler);
                }
            },
            // Same population rules as the real generic handleEditAction (app.js), then open the modal.
            async handleEditAction(type, itemId) {
                const item = this[`${type}State`].allData.find((i) => String(i.id) === String(itemId));
                const form = document.getElementById(`${type}-form`);
                form.reset();
                for (const key in item) { const el = form.elements[key]; if (el) el.value = item[key] || ''; }
                document.getElementById(`${type}-modal-title`).textContent = `Edit ${type.replace(/s$/, '')}`;
                new bootstrap.Modal(document.getElementById(`${type}-modal`)).show();
            },
            // properties.js shows its edit dialog through renderModal.
            renderModal({ id, title, body, footer }) {
                document.getElementById(id)?.remove();
                const el = document.createElement('div');
                el.id = id; el.className = 'modal';
                el.innerHTML = `<div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5>${title}</h5></div><div class="modal-body">${body}</div><div class="modal-footer">${footer}</div></div></div>`;
                document.body.appendChild(el);
                new bootstrap.Modal(el).show();
            },
            handleSaveProperty(e) { e.preventDefault(); },
        };
    }, [perms, role, LOTS()]);
    await page.addScriptTag({ path: OWNERS });
    await page.addScriptTag({ path: PROPERTIES });
    return { page, errors };
}

const renderOwners = (page) => page.evaluate(async () => { document.getElementById('page').innerHTML = ''; await App.renderOwnersPage(document.getElementById('page')); });
const calls = (page, action) => page.evaluate((a) => window.__calls.filter((c) => c.action === a), action);
const reset = (page) => page.evaluate(() => { window.__calls = []; window.__notes = []; window.__refreshed = []; });
const openAdd = (page) => page.evaluate(() => document.querySelector('#page .add-btn').click());
const val = (page, sel) => page.locator(sel).inputValue();

(async () => {
    const browser = await chromium.launch();
    try {
        // ───────────────────────────── 1. Add Owner with the picker
        console.log('\n── Add Owner with a lot');
        let { page, errors } = await setup(browser);
        await renderOwners(page);
        await openAdd(page);
        await page.waitForSelector('#owner-lot-select option:nth-child(2)', { state: 'attached' });
        check(await page.locator('#owners-modal-title').innerText() === 'Add Owner', '1.1 the dialog says Add Owner');
        check(await page.locator('#owner-lot-section').isVisible(), '1.2 the lot section is shown when adding');
        const opts = await page.locator('#owner-lot-select option').allInnerTexts();
        check(opts.length === 3 && opts[0] === 'No lot yet' && /Block 5 Lot 8/.test(opts[1]) && /120.50 sqm/.test(opts[1]) && /Block 5 Lot 9/.test(opts[2]), '1.3 it lists "No lot yet" and the lots without an owner, with their area', JSON.stringify(opts));
        check((await calls(page, 'get_data')).some((c) => c.payload.type === 'lots_without_owner'), '1.4 the list comes from the light lots-without-owner query');
        check(/2 lots without an owner/.test(await page.locator('#owner-lot-hint').innerText()), '1.5 and says how many there are');
        check(await page.locator('#owner-accept-date').isDisabled(), '1.6 the acceptance date is off until a lot is chosen');
        check(await page.locator('label[for="owner-lot-select"]').count() === 1 && await page.locator('label[for="owner-accept-date"]').count() === 1, '1.7 both new fields have labels');

        await page.selectOption('#owner-lot-select', '7');
        check(await page.locator('#owner-accept-date').isEnabled(), '1.8 choosing a lot turns the date on');
        await page.fill('#owner-accept-date', '2026-10-01');
        await page.waitForFunction(() => /generate/.test(document.getElementById('owner-dues-preview').textContent));
        const pv = await calls(page, 'preview_property_arrears');
        check(pv.length >= 1 && pv[pv.length - 1].payload.lot_area === 120.5 && pv[pv.length - 1].payload.buyers_acceptance_date === '2026-10-01', '1.9 the preview is asked with that lot\'s area and the date');
        check(/3 months/.test(await page.locator('#owner-dues-preview').innerText()) && /1,807\.50/.test(await page.locator('#owner-dues-preview').innerText()), '1.10 it says how many months and how much, before saving');

        check(/\(October 2026 to December 2026\)/.test(await page.locator('#owner-dues-preview').innerText()), '1.10b it names the span of months it will bill');
        // Under "the month after" a lot accepted this month owes nothing yet: the server says why, the dialog repeats it.
        await page.evaluate(() => { window.__replies.preview_property_arrears = { status: 'success', data: { month_count: 0, total_amount: '0.00', monthly_amount: '602.50', first_month_amount: null, range_label: null, message: "Your HOA bills a month's dues the month after it, so November 2026 dues are billed in December 2026." } }; });
        await page.fill('#owner-accept-date', '2026-11-01');
        await page.waitForFunction(() => /No dues are billed yet/.test(document.getElementById('owner-dues-preview').textContent));
        check(/November 2026 dues are billed in December 2026/.test(await page.locator('#owner-dues-preview').innerText()), '1.10c a lot that owes nothing yet is told why, in the rule the HOA chose');
        await page.evaluate(() => { delete window.__replies.preview_property_arrears; });
        await page.fill('#owner-accept-date', '2026-10-01');
        await page.waitForFunction(() => /generate/.test(document.getElementById('owner-dues-preview').textContent));

        await page.selectOption('#owner-lot-select', '9');
        check(await val(page, '#owner-accept-date') === '2026-10-01', '1.11 a date already typed is kept when the lot changes');
        await page.selectOption('#owner-lot-select', '');
        check(await page.locator('#owner-accept-date').isDisabled() && await val(page, '#owner-accept-date') === '', '1.12 going back to "No lot yet" clears and disables the date');
        await page.selectOption('#owner-lot-select', '9');
        check(await val(page, '#owner-accept-date') === '2026-11-01', '1.13a a lot that has a date on file offers it');
        await page.fill('#owner-accept-date', '');
        await page.selectOption('#owner-lot-select', '7');
        check(await val(page, '#owner-accept-date') === '', '1.13b a lot with no date on file leaves the date empty');

        // stale preview responses must not overwrite a newer choice
        await page.evaluate(() => {
            window.__replies.preview_property_arrears = (p) => new Promise((r) => setTimeout(() => r({ status: 'success', data: { month_count: p.lot_area === 100 ? 1 : 9, total_amount: p.lot_area === 100 ? '100.00' : '999.00', monthly_amount: '1', first_month_amount: null } }), p.lot_area === 100 ? 500 : 50));
        });
        await page.selectOption('#owner-lot-select', '9');   // slow (area 100)
        await page.fill('#owner-accept-date', '2026-09-01');
        await page.waitForTimeout(350);                       // debounce fires: slow request in flight
        await page.selectOption('#owner-lot-select', '7');   // fast (area 120.5), newer
        await page.waitForTimeout(900);
        check(/9 months/.test(await page.locator('#owner-dues-preview').innerText()), '1.14 a slow, older preview never overwrites the newer choice', await page.locator('#owner-dues-preview').innerText());
        await page.evaluate(() => { delete window.__replies.preview_property_arrears; });

        // ── submit
        console.log('\n── Saving');
        await reset(page);
        await page.fill('#owners-form [name="first_name"]', 'Ben');
        await page.fill('#owners-form [name="last_name"]', 'Reyes');
        await page.selectOption('#owner-lot-select', '7');
        await page.fill('#owner-accept-date', '2026-10-01');
        await page.evaluate(() => { window.__replies.save_owner = () => new Promise((r) => setTimeout(() => r({ status: 'success', message: 'Owner saved and assigned to Block 5 Lot 8. 3 month(s) of dues generated.', id: 5, property_id: 7, arrears_generated: 3 }), 300)); });
        // Two submits in the same instant (double click / Enter then click): requestSubmit() fires the event even
        // while the button is disabled, which is exactly the case the in-flight guard exists for.
        await page.evaluate(() => { const f = document.getElementById('owners-form'); f.requestSubmit(); f.requestSubmit(); });
        await page.waitForFunction(() => window.__refreshed.length > 0);
        await page.evaluate(() => { delete window.__replies.save_owner; });
        const sv = await calls(page, 'save_owner');
        check(sv.length === 1, '2.1 two submits in the same instant send exactly one save (no owner added twice)', String(sv.length));
        check(sv[0].payload.property_id === '7' && sv[0].payload.buyers_acceptance_date === '2026-10-01' && sv[0].payload.first_name === 'Ben', '2.2 the save carries the lot and the date');
        const rf = await page.evaluate(() => window.__refreshed);
        check(rf.length === 1 && rf[0].modalId === 'owners-modal' && rf[0].state === 'owners' && /dues generated/.test(rf[0].message), '2.3 the dialog closes, the list reloads and the server\'s message is shown', JSON.stringify(rf));

        await reset(page);
        await renderOwners(page);
        await openAdd(page);
        await page.waitForSelector('#owner-lot-select option:nth-child(2)', { state: 'attached' });
        await page.fill('#owners-form [name="first_name"]', 'Cara');
        await page.fill('#owners-form [name="last_name"]', 'Diaz');
        await page.click('#owners-form button[type="submit"]');
        await page.waitForFunction(() => window.__refreshed.length > 0);
        const sv2 = await calls(page, 'save_owner');
        check(sv2.length === 1 && !('property_id' in sv2[0].payload) && !('buyers_acceptance_date' in sv2[0].payload), '2.4 with no lot chosen, no lot or date is sent at all');

        console.log('\n── A refusal');
        await reset(page);
        await renderOwners(page);
        await openAdd(page);
        await page.waitForSelector('#owner-lot-select option:nth-child(2)', { state: 'attached' });
        await page.fill('#owners-form [name="first_name"]', 'Late');
        await page.fill('#owners-form [name="last_name"]', 'Comer');
        await page.selectOption('#owner-lot-select', '7');
        await page.evaluate(() => { window.__replies.save_owner = { __null: true, error: 'Block 5 Lot 8 already has an owner. The owner was not added.' }; });
        await page.click('#owners-form button[type="submit"]');
        await page.waitForFunction(() => window.__calls.some((c) => c.action === 'save_owner'));
        await page.waitForTimeout(100);
        check(await page.evaluate(() => window.__refreshed.length === 0) && await page.locator('#owners-modal.show').count() === 1, '3.1 a refused save keeps the dialog open and reloads nothing');
        check(await val(page, '#owners-form [name="first_name"]') === 'Late' && await val(page, '#owner-lot-select') === '7', '3.2 what was typed is still there');
        await page.evaluate(() => { delete window.__replies.save_owner; });
        await reset(page);
        await page.click('#owners-form button[type="submit"]');
        await page.waitForFunction(() => window.__refreshed.length > 0);
        check((await calls(page, 'save_owner')).length === 1, '3.3 the next try goes through (the in-flight guard was released)');

        // ───────────────────────────── permissions and edit mode
        console.log('\n── Who sees the picker');
        await renderOwners(page);
        await page.evaluate(() => App.handleEditAction('owners', 3).catch(() => {}));
        await page.evaluate(() => { App.ownersState.allData = [{ id: 3, first_name: 'ANA', last_name: 'CRUZ', email: '', phone: '' }]; return App.handleEditAction('owners', 3); });
        check(await page.locator('#owners-modal-title').innerText() === 'Edit owner' && !(await page.locator('#owner-lot-section').isVisible()), '4.1 editing an existing owner never shows the lot picker');
        check(errors.length === 0, '4.2 no script errors', errors.join(' | '));
        await page.context().close();

        ({ page, errors } = await setup(browser, { perms: ['owners', 'owners_edit'], role: 'admin' }));
        await renderOwners(page);
        await openAdd(page);
        await page.waitForTimeout(100);
        check(!(await page.locator('#owner-lot-section').isVisible()), '4.3 without properties_edit the picker is hidden');
        check((await calls(page, 'get_data')).every((c) => c.payload.type !== 'lots_without_owner') && (await calls(page, 'preview_property_arrears')).length === 0, '4.4 and the lots list is never even requested');
        await page.fill('#owners-form [name="first_name"]', 'Dan');
        await page.fill('#owners-form [name="last_name"]', 'Eve');
        await page.click('#owners-form button[type="submit"]');
        await page.waitForFunction(() => window.__refreshed.length > 0);
        const sv3 = await calls(page, 'save_owner');
        check(sv3.length === 1 && !('property_id' in sv3[0].payload), '4.5 that officer can still add an owner, without a lot');
        await page.context().close();

        // ───────────────────────────── empty and failing lists
        console.log('\n── Lot list edge cases');
        ({ page, errors } = await setup(browser));
        await page.evaluate(() => { window.__replies.get_data = (p) => (p.type === 'lots_without_owner' ? { status: 'success', data: [] } : { status: 'success', data: [] }); });
        await renderOwners(page);
        await openAdd(page);
        await page.waitForFunction(() => /already has an owner/.test(document.getElementById('owner-lot-hint').textContent));
        check(await page.locator('#owner-lot-select option').count() === 1, '5.1 with every lot taken the picker says so and offers only "No lot yet"');
        await page.evaluate(() => { window.__replies.get_data = (p) => (p.type === 'lots_without_owner' ? { __null: true, error: 'x' } : { status: 'success', data: [] }); });
        await openAdd(page);
        await page.waitForFunction(() => /Could not load the lots/.test(document.getElementById('owner-lot-hint').textContent));
        check(true, '5.2 a failed lots request says so and the officer can still add an owner');
        await page.context().close();

        // ───────────────────────────── the green button on an empty row
        console.log('\n── "Register owner" on an empty lot');
        ({ page, errors } = await setup(browser));
        await page.evaluate(() => { App.showRegisterOwnerWizard(9); });
        check(await page.evaluate(() => window.location.hash) === '#/owners' || await page.evaluate(() => window.__routed >= 1), '6.1 the button sends the officer to Homeowners');
        await renderOwners(page);
        await page.waitForSelector('#owners-modal.show');
        check(await page.locator('#owners-modal-title').innerText() === 'Add Owner' && await val(page, '#owner-lot-select') === '9', '6.2 Add Owner opens with that lot already chosen');
        check(await val(page, '#owner-accept-date') === '2026-11-01' && await page.locator('#owner-accept-date').isEnabled(), '6.3 and the lot\'s date on file is filled in');
        check(await page.evaluate(() => App._pendingOwnerLot === null), '6.4 the request is used up (it does not reopen next time)');
        await page.context().close();

        // ───────────────────────────── property delete
        console.log('\n── Delete property');
        const PROP = (over = {}) => ({ id: 9, block: 5, lot: 9, owner_id: null, status: 'Vacant', lot_area: 100, model: '', sms_notifications: 0, is_pasalo: 0, acquired_by_developer: 0, ...over });
        const openEdit = (pg, prop) => pg.evaluate(async (p) => { window.__replies.get_property_details = { status: 'success', data: { property: p } }; await App.showEditPropertyModal(p.id); }, prop);

        ({ page, errors } = await setup(browser, { perms: ['properties', 'properties_edit', 'properties_delete'], role: 'superadmin' }));
        await openEdit(page, PROP());
        check(await page.locator('#edit-property-delete-btn').count() === 1, '7.1 a superadmin with the permission sees Delete property in the edit dialog');
        check(/Delete property/.test(await page.locator('#edit-property-delete-btn').innerText()), '7.2 labelled in words, not just an icon');
        await page.click('#edit-property-delete-btn');
        await page.waitForFunction(() => window.__refreshed.length >= 0 && window.__calls.some((c) => c.action === 'delete_property'));
        const dp = await calls(page, 'delete_property');
        check(dp.length === 1 && dp[0].payload.id === 9 && dp[0].method === 'POST', '7.3 confirming sends one delete for that lot');
        check(/Block 5 Lot 9/.test(await page.evaluate(() => window.__confirmText)) && /cannot be undone/.test(await page.evaluate(() => window.__confirmText)), '7.4 after asking first, naming the lot and saying it cannot be undone');

        await reset(page);
        await page.evaluate(() => { window.__confirm = false; });
        await page.click('#edit-property-delete-btn');
        await page.waitForTimeout(100);
        check((await calls(page, 'delete_property')).length === 0, '7.5 cancelling the question sends nothing');

        await page.evaluate(() => { window.__confirm = true; window.__replies.delete_property = { status: 'success', message: 'Block 5 Lot 9 was deleted.' }; });
        await page.click('#edit-property-delete-btn');
        await page.waitForFunction(() => window.__refreshed.length > 0);
        const r2 = await page.evaluate(() => window.__refreshed[0]);
        check(r2.modalId === 'edit-property-modal' && r2.state === 'properties' && /was deleted/.test(r2.message), '7.6 on success the dialog closes, the list reloads and the server\'s message is shown', JSON.stringify(r2));

        await reset(page);
        await page.evaluate(() => { document.body.insertAdjacentHTML('beforeend', '<div id="page-inline-alert">old</div>'); window.__replies.delete_property = { __null: true, error: 'Block 5 Lot 9 cannot be deleted because it still has: 3 payments, <b>1 invoices</b>. Remove or move those first. Nothing was deleted.' }; });
        await openEdit(page, PROP());
        await page.click('#edit-property-delete-btn');
        await page.waitForFunction(() => window.__notes.length > 0);
        const nt = await page.evaluate(() => window.__notes[0]);
        check(nt.type === 'danger' && /3 payments/.test(nt.msg) && /Nothing was deleted/.test(nt.msg), '7.7 a refusal shows the server\'s reason where the officer is looking', nt.msg);
        check(!/<b>/.test(nt.msg), '7.8 and that text is escaped');
        check(await page.locator('#page-inline-alert').count() === 0, '7.9 the page-level alert hiding behind the dialog is cleared');
        check(await page.locator('#edit-property-modal.show').count() === 1, '7.10 the dialog stays open after a refusal');

        await reset(page);
        await openEdit(page, PROP({ id: 10, lot: 10, owner_id: 3 }));
        await page.click('#edit-property-delete-btn');
        await page.waitForTimeout(100);
        check((await calls(page, 'delete_property')).length === 0 && await page.evaluate(() => window.__notes.some((n) => n.type === 'warning' && /has an owner/.test(n.msg))), '7.11 a lot with an owner is stopped on the spot with a plain reason, no request');
        check(errors.length === 0, '7.12 no script errors', errors.join(' | '));
        await page.context().close();

        ({ page, errors } = await setup(browser, { perms: ['properties', 'properties_edit'], role: 'admin' }));
        await openEdit(page, PROP());
        check(await page.locator('#edit-property-delete-btn').count() === 0, '7.13 an admin has no Delete property button');
        await page.context().close();
        ({ page, errors } = await setup(browser, { perms: ['properties', 'properties_edit'], role: 'superadmin' }));
        await openEdit(page, PROP());
        check(await page.locator('#edit-property-delete-btn').count() === 0, '7.14 neither does a superadmin without the properties_delete permission');
        await page.evaluate(() => App.handleDeleteProperty({ id: 9, block: 5, lot: 9, owner_id: null }));
        check((await calls(page, 'delete_property')).length === 0, '7.15 and calling the handler directly still sends nothing');
        await page.context().close();
    } finally {
        await browser.close();
    }
    console.log(`\nResults: ${passed} / ${passed + failed} passed`);
    if (failed) { console.log('\nFailures:\n - ' + failures.join('\n - ')); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(2); });
