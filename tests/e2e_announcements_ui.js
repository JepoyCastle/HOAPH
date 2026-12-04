'use strict';
/**
 * tests/e2e_announcements_ui.js  (HOAPH announcements: Draft / Publish)
 *
 * Runs the REAL app/js/modules/announcements.js in a real browser against a stubbed App, a stubbed Bootstrap modal
 * and a stubbed API. Nothing here touches a network or a server.
 *
 *   node tests/e2e_announcements_ui.js
 *
 * Covers: no "send via email" checkbox and no per-row email button; Save draft / Publish are separate buttons and
 * the right one is offered for a new item, a draft and a published item; the payload carries status draft or
 * published and no send_email; Enter in a box never submits; a double click sends one request; a refused save keeps
 * the modal open; Priority/Category are filled even when the lookup lists are empty and a stored value that is no
 * longer in the list is kept; the plain textarea works when the editor never loads; drafts are labelled in the list
 * and the overview; the list asks the server for drafts; the AI panel only sees published rows.
 */
const path = require('node:path');
const { chromium } = require('playwright');

const MODULE = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'announcements.js');
let passed = 0, failed = 0;
const failures = [];
function check(cond, label, detail = '') {
    if (cond) { passed++; console.log('  ✓ ' + label); }
    else { failed++; failures.push(label + (detail ? ' — ' + detail : '')); console.log('  ✗ ' + label + (detail ? ' — ' + detail : '')); }
}

const ROWS = () => ([
    { id: 1, title: 'Water <b>interruption</b>', content: '<p>Tomorrow 9-5</p>', priority: 'high', category: 'maintenance', expires_at: '2026-12-31', created_at: '2026-12-01 09:00:00', is_draft: 0, first_name: 'Ana', last_name: 'Cruz' },
    { id: 2, title: 'Christmas party', content: '<p>Clubhouse</p>', priority: 'normal', category: 'events', expires_at: null, created_at: '2026-12-02 10:00:00', is_draft: 1, first_name: 'Ana', last_name: 'Cruz' },
    { id: 3, title: 'Old notice', content: '<p>x</p>', priority: 'critical', category: 'legacy', expires_at: null, created_at: '2026-11-01 10:00:00', is_draft: 0, first_name: 'Ben', last_name: 'Reyes' },
]);

async function setup(browser, { lookups = true, tinymce = false } = {}) {
    const page = await (await browser.newContext({ viewport: { width: 1100, height: 900 } })).newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setContent('<!doctype html><html><body><div id="page"></div><div id="modal-container"></div><div id="ai"></div></body></html>');
    await page.evaluate(([withLookups, withTiny, rows]) => {
        window.__calls = []; window.__notes = []; window.__routed = 0; window.__replies = {}; window.__aiRows = null; window.__tinyInits = 0;
        window.bootstrap = { Modal: class {
            constructor(el) { this.el = el; el.__modal = this; }
            static getInstance(el) { return el.__modal || null; }
            show() { this.el.classList.add('show'); this.el.dispatchEvent(new Event('show.bs.modal')); this.el.dispatchEvent(new Event('shown.bs.modal')); }
            hide() { this.el.classList.remove('show'); this.el.dispatchEvent(new Event('hidden.bs.modal')); }
        } };
        if (withTiny) {
            let html = '';
            window.tinymce = {
                init(cfg) { window.__tinyInits++; const ed = { on(ev, fn) { if (ev === 'init') setTimeout(fn, 0); }, setContent(c) { html = c; }, getContent() { return html; } }; window.__tinyEditor = ed; cfg.setup(ed); return Promise.resolve([ed]); },
                get() { return window.__tinyEditor || null; },
                remove() { window.__tinyEditor = null; },
            };
        }
        window.HOAInsights = { announcements(list) { window.__aiRows = list; return '<div class="ai-ok">ai</div>'; } };
        const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        window.App = {
            user: { role: 'admin' }, settings: { mod_announcements_default_priority: 'high' },
            announcementsState: { allData: [], currentPage: 1, rowsPerPage: 10, sortBy: 'created_at', sortDir: 'desc', filterText: '' },
            _perms: { announcements: 1, announcements_edit: 1, announcements_delete: 1 },
            _lookups: withLookups ? {
                announcement_priority: [{ lookup_key: 'low', label: 'Low', badge_color: 'secondary' }, { lookup_key: 'normal', label: 'Normal', badge_color: 'info' }, { lookup_key: 'high', label: 'High', badge_color: 'warning' }, { lookup_key: 'urgent', label: 'Urgent', badge_color: 'danger' }],
                announcement_category: [{ lookup_key: 'general', label: 'General', badge_color: 'secondary' }, { lookup_key: 'maintenance', label: 'Maintenance', badge_color: 'warning' }, { lookup_key: 'events', label: 'Events', badge_color: 'primary' }],
            } : {},
            sanitizeHTML: esc,
            sanitizeRichHTML: (s) => String(s),
            isModuleEnabled: () => true, hasAccess(k) { return !!this._perms[k]; },
            renderModuleDisabled() {}, renderAccessDenied() {},
            getLookupOptions(c) { return this._lookups?.[c] ?? []; },
            getLookupLabel(c, k) { const e = (this._lookups?.[c] || []).find((v) => v.lookup_key === k); return e?.label ?? k ?? ''; },
            getLookupBadgeColor(c, k) { const e = (this._lookups?.[c] || []).find((v) => v.lookup_key === k); return e?.badge_color || 'secondary'; },
            buildLookupOptionsHTML(c, sel = '') { return this.getLookupOptions(c).map((o) => `<option value="${esc(o.lookup_key)}"${String(o.lookup_key) === String(sel) ? ' selected' : ''}>${esc(o.label)}</option>`).join(''); },
            notify: { success(m) { window.__notes.push({ t: 'success', m }); }, warning(m) { window.__notes.push({ t: 'warning', m }); }, info(m) { window.__notes.push({ t: 'info', m }); } },
            router() { window.__routed++; },
            hideModalAndRefresh(modalId, message, stateToReset) { if (stateToReset && this[`${stateToReset}State`]) this[`${stateToReset}State`].allData = []; this.router(); },
            async api(action, payload, method) {
                window.__calls.push({ action, payload, method });
                let r = window.__replies[action];
                if (typeof r === 'function') r = await r(payload);
                if (r && r.__null) return null;
                if (r === undefined && action === 'get_data') return { status: 'success', data: rows };
                if (r === undefined && action === 'save_announcement') return { status: 'success', message: 'Announcement published. Emailed 3 homeowners.', announcement_id: 5 };
                return r === undefined ? null : r;
            },
            // Same population rules as the real generic handleEditAction (app.js), then open the modal.
            async handleEditAction(type, itemId) {
                const item = this[`${type}State`].allData.find((i) => String(i.id) === String(itemId));
                const form = document.getElementById(`${type}-form`);
                form.reset();
                for (const key in item) { const el = form.elements[key]; if (el) { if (el.type === 'checkbox') el.checked = (Number(item[key]) === 1); else el.value = item[key] || ''; } }
                document.getElementById(`${type}-modal-title`).textContent = `Edit ${type.replace(/s$/, '')}`;
                new bootstrap.Modal(document.getElementById(`${type}-modal`)).show();
            },
            // Minimal stand-in for the generic CRUD shell: builds the modal once, wires submit, keeps the config.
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
        };
    }, [lookups, tinymce, ROWS()]);
    await page.addScriptTag({ path: MODULE });
    return { page, errors };
}

const render = (page) => page.evaluate(async () => { document.getElementById('page').innerHTML = ''; await App.renderAnnouncementsPage(document.getElementById('page')); });
const calls = (page, action) => page.evaluate((a) => window.__calls.filter((c) => c.action === a), action);
const reset = (page) => page.evaluate(() => { window.__calls = []; window.__notes = []; window.__routed = 0; });
const openNew = async (page) => { await page.evaluate(() => { document.querySelector('#page .add-btn').click(); }); };
const openEdit = async (page, id) => { await page.evaluate((i) => App.handleEditAction('announcements', i), id); };
const val = (page, sel) => page.locator(sel).inputValue();

(async () => {
    const browser = await chromium.launch();
    try {
        // ───────────────────────────── 1. markup, list, overview
        console.log('\n── The form and the list');
        let { page, errors } = await setup(browser);
        await render(page);
        check((await calls(page, 'get_data'))[0].payload.include_drafts === 1 && (await calls(page, 'get_data'))[0].payload.type === 'announcements', '1.1 the list asks the server for drafts too (officers finish them here)');
        check(await page.locator('#announcements-form [name="send_email"], #send_email').count() === 0, '1.2 there is no "send via email" checkbox any more');
        check(await page.locator('#announcements-form button[type="submit"]').count() === 2
            && await page.locator('#announcement-save-draft-btn[data-status="draft"]').count() === 1
            && await page.locator('#announcement-publish-btn[data-status="published"]').count() === 1, '1.3 Save draft and Publish are two separate submit buttons');
        check(await page.locator('#announcements-form label[for="announcement-title"]').count() === 1 && await page.locator('label[for="announcement-priority"]').count() === 1
            && await page.locator('label[for="announcement-category"]').count() === 1 && await page.locator('label[for="announcement-expires"]').count() === 1
            && await page.locator('label[for="announcement-content"]').count() === 1, '1.4 every field has a label tied to it');
        const cfg = await page.evaluate(() => {
            const c = window.__crud, rows = App.announcementsState.allData;
            const fmtTitle = c.columnConfig.title.formatter, fmtDate = c.columnConfig.created_at.formatter, fmtBy = c.columnConfig.author.formatter;
            return {
                titleDraft: fmtTitle(rows[1].title, rows[1]), titlePub: fmtTitle(rows[0].title, rows[0]), titleBare: fmtTitle('Plain'),
                dateDraft: fmtDate(rows[1].created_at, rows[1]), datePub: fmtDate(rows[0].created_at, rows[0]),
                by: fmtBy(null, rows[0]), actions: c.actionColumnRenderer(rows[1]),
            };
        });
        check(/Draft/.test(cfg.titleDraft) && !/Draft/.test(cfg.titlePub) && !/Draft/.test(cfg.titleBare), '1.5 a draft is badged in the Title column, a published row is not');
        check(/&lt;b&gt;interruption/.test(cfg.titlePub) && !/<b>/.test(cfg.titlePub), '1.6 titles are escaped');
        check(/Not posted/.test(cfg.dateDraft) && !/Not posted/.test(cfg.datePub), '1.7 a draft says it was not posted');
        check(cfg.by === 'Ana Cruz', '1.8 "Posted By" shows the author', cfg.by);
        check(!/email-ann-btn|Email Homeowners|bi-envelope/.test(cfg.actions) && /edit-btn/.test(cfg.actions) && /delete-btn/.test(cfg.actions) && /aria-label/.test(cfg.actions), '1.9 no per-row email button; edit and delete are there with names');
        const noDelete = await page.evaluate(() => { App._perms.announcements_delete = 0; const r = window.__crud.actionColumnRenderer(App.announcementsState.allData[0]); App._perms.announcements_delete = 1; return r; });
        check(/edit-btn/.test(noDelete) && !/delete-btn/.test(noDelete), '1.10 delete is only offered with the delete permission');
        const ai = await page.evaluate(() => window.__aiRows.map((r) => r.id));
        check(JSON.stringify(ai) === JSON.stringify([1, 3]), '1.11 the AI panel only sees published announcements', JSON.stringify(ai));

        await page.evaluate(() => App.showAnnouncementOverviewModal(2));
        const ovDraft = await page.locator('#announcement-overview-modal').innerText();
        check(/Draft/.test(ovDraft) && /Only officers can see this/.test(ovDraft) && /Edit \/ Publish/.test(ovDraft), '1.12 the overview of a draft says it is private and offers Edit / Publish');
        await page.evaluate(() => App.showAnnouncementOverviewModal(1));
        const ovPub = await page.locator('#announcement-overview-modal').innerText();
        check(!/Draft/.test(ovPub) && /Edit/.test(ovPub), '1.13 the overview of a published one is unchanged');

        // ───────────────────────────── 2. new item
        console.log('\n── A new announcement');
        await reset(page);
        await openNew(page);
        check(await page.locator('#announcements-modal-title').innerText() === 'Create Announcement', '2.1 the title says Create Announcement');
        check(await page.locator('#announcement-save-draft-btn').isVisible() && /Publish/.test(await page.locator('#announcement-publish-btn').innerText()), '2.2 Save draft and Publish are both offered');
        check(/private/i.test(await page.locator('#announcement-mail-hint').innerText()) && /opted in/.test(await page.locator('#announcement-mail-hint').innerText()), '2.3 the hint says a draft is private and publish emails opted-in homeowners');
        check(await val(page, '#announcement-priority') === 'high', '2.4 Priority starts at the HOA\'s configured default', await val(page, '#announcement-priority'));
        check(await val(page, '#announcement-category') === 'general', '2.5 Category starts at General');
        check(await page.locator('#announcement-priority option').count() === 4 && await page.locator('#announcement-category option').count() === 3, '2.6 the selects are filled');

        await page.fill('#announcement-title', 'Gate repairs');
        await page.fill('#announcement-content', 'Line one\nLine <two>');
        await page.click('#announcement-save-draft-btn');
        await page.waitForFunction(() => window.__routed > 0);
        let s = await calls(page, 'save_announcement');
        check(s.length === 1 && s[0].payload.status === 'draft' && s[0].payload.id === '' && s[0].payload.title === 'Gate repairs', '2.7 Save draft sends status draft');
        check(!('send_email' in s[0].payload), '2.8 no send_email flag is sent at all');
        check(s[0].payload.content === 'Line one<br>Line &lt;two&gt;', '2.9 with no editor, the plain box keeps line breaks and escapes what was typed', s[0].payload.content);
        let n = await page.evaluate(() => window.__notes);
        check(n.length === 1 && n[0].t === 'success' && /Emailed 3/.test(n[0].m), '2.10 the server\'s message is shown');
        check(await page.evaluate(() => App.announcementsState.allData.length === 0), '2.11 the list is reloaded');

        await reset(page);
        await render(page);
        await openNew(page);
        await page.fill('#announcement-title', 'Meeting');
        await page.click('#announcement-publish-btn');
        await page.waitForFunction(() => window.__routed > 0);
        s = await calls(page, 'save_announcement');
        check(s.length === 1 && s[0].payload.status === 'published', '2.12 Publish sends status published');

        console.log('\n── Safety: nothing publishes by accident');
        await reset(page);
        await render(page);
        await openNew(page);
        await page.fill('#announcement-title', 'Enter test');
        await page.press('#announcement-title', 'Enter');
        await page.press('#announcement-expires', 'Enter');
        check((await calls(page, 'save_announcement')).length === 0, '3.1 pressing Enter in a box does not submit anything');
        await page.evaluate(() => document.getElementById('announcements-form').requestSubmit());
        await page.waitForFunction(() => window.__routed > 0);
        s = await calls(page, 'save_announcement');
        check(s.length === 1 && s[0].payload.status === 'draft', '3.2 a submit with no button pressed saves a draft, never a publish');

        await reset(page);
        await render(page);
        await openNew(page);
        await page.fill('#announcement-title', 'Double');
        await page.evaluate(() => { window.__replies.save_announcement = () => new Promise((r) => setTimeout(() => r({ status: 'success', message: 'ok', announcement_id: 9 }), 300)); });
        await page.evaluate(() => { const f = document.getElementById('announcements-form'); f.requestSubmit(document.getElementById('announcement-publish-btn')); f.requestSubmit(); });
        const during = await page.evaluate(() => [...document.querySelectorAll('#announcements-form button[type="submit"]')].map((b) => b.disabled));
        await page.waitForFunction(() => window.__routed > 0);
        check((await calls(page, 'save_announcement')).length === 1, '3.3 two quick submits send one request (one save, one email)');
        check(during.every(Boolean), '3.4 the buttons are disabled while the save is running', JSON.stringify(during));

        await reset(page);
        await render(page);
        await openNew(page);
        await page.fill('#announcement-title', 'Refused');
        await page.fill('#announcement-content', 'keep me');
        await page.evaluate(() => { window.__replies.save_announcement = { __null: true }; });
        await page.click('#announcement-publish-btn');
        await page.waitForFunction(() => window.__calls.some((c) => c.action === 'save_announcement'));
        await page.waitForTimeout(100);
        check(await page.evaluate(() => window.__routed === 0 && window.__notes.length === 0), '3.5 a refused save does not report success or reload the list');
        check(await val(page, '#announcement-title') === 'Refused' && await val(page, '#announcement-content') === 'keep me' && await page.locator('#announcements-modal.show').count() === 1, '3.6 the modal stays open with what was typed');
        check(await page.locator('#announcement-publish-btn').isEnabled() && await page.locator('#announcement-save-draft-btn').isEnabled(), '3.7 the buttons work again');

        await reset(page);
        await page.fill('#announcement-title', '   ');
        await page.click('#announcement-publish-btn');
        check((await calls(page, 'save_announcement')).length === 0 && await page.evaluate(() => window.__notes.some((x) => x.t === 'warning' && /title/i.test(x.m))), '3.8 a blank title is stopped with a message, no request');

        // ───────────────────────────── 4. editing
        console.log('\n── Editing a draft and a published one');
        await reset(page);
        await render(page);
        await openEdit(page, 2);
        check(await page.locator('#announcements-modal-title').innerText() === 'Edit Draft', '4.1 a draft opens as Edit Draft');
        check(await page.locator('#announcement-save-draft-btn').isVisible() && /Publish/.test(await page.locator('#announcement-publish-btn').innerText()), '4.2 a draft can be saved again or published');
        check(await val(page, '#announcement-title') === 'Christmas party' && await val(page, '#announcement-category') === 'events', '4.3 the fields are filled from the draft');

        await page.evaluate(() => { window.__replies.save_announcement = undefined; });
        await openEdit(page, 1);
        check(await page.locator('#announcements-modal-title').innerText() === 'Edit Announcement', '4.4 a published one opens as Edit Announcement');
        check(!(await page.locator('#announcement-save-draft-btn').isVisible()) && await page.locator('#announcement-save-draft-btn').isDisabled(), '4.5 "Save draft" is not offered for something homeowners already saw');
        check(/Save changes/.test(await page.locator('#announcement-publish-btn').innerText()) && /already seen/.test(await page.locator('#announcement-mail-hint').innerText()) && /no new email/.test(await page.locator('#announcement-mail-hint').innerText()), '4.6 the button says Save changes and the hint says no new email goes out');
        await page.click('#announcement-publish-btn');
        await page.waitForFunction(() => window.__routed > 0);
        s = await calls(page, 'save_announcement');
        check(s.length === 1 && s[0].payload.id === '1' && s[0].payload.status === 'published', '4.7 saving a published item sends status published and its id');
        check(s[0].payload.expires_at === '2026-12-31' && s[0].payload.priority === 'high' && s[0].payload.category === 'maintenance', '4.8 its priority, category and expiry are kept');
        check(s[0].payload.content === '<p>Tomorrow 9-5</p>', '4.8b existing HTML content opened in the plain box is sent as it was, not escaped', s[0].payload.content);

        await reset(page);
        await render(page);
        await openEdit(page, 3);
        check(await val(page, '#announcement-priority') === 'critical' && await val(page, '#announcement-category') === 'legacy', '4.9 a stored priority/category that is no longer in the list is kept, not reset');
        await page.click('#announcement-publish-btn');
        await page.waitForFunction(() => window.__routed > 0);
        s = await calls(page, 'save_announcement');
        check(s[0].payload.priority === 'critical' && s[0].payload.category === 'legacy', '4.10 and it is saved unchanged');

        await reset(page);
        await render(page);
        await openEdit(page, 2);
        await openNew(page);
        check(await page.locator('#announcements-modal-title').innerText() === 'Create Announcement' && await page.locator('#announcement-save-draft-btn').isVisible() && await val(page, '#announcement-title') === '', '4.11 opening Create after editing starts clean');
        check(errors.length === 0, '4.12 no script errors', errors.join(' | '));
        await page.context().close();

        // ───────────────────────────── 5. empty lookups, editor present
        console.log('\n── Empty lookup lists');
        ({ page, errors } = await setup(browser, { lookups: false }));
        await render(page);
        await openNew(page);
        const pri = await page.locator('#announcement-priority option').allInnerTexts();
        const cat = await page.locator('#announcement-category option').allInnerTexts();
        check(pri.length >= 4 && pri.includes('Normal') && cat.includes('General'), '5.1 Priority and Category still have choices when the HOA\'s lists are empty', JSON.stringify([pri, cat]));
        check(await val(page, '#announcement-priority') === 'high', '5.2 and the configured default priority is still selected');
        check(errors.length === 0, '5.3 no script errors', errors.join(' | '));
        await page.context().close();

        console.log('\n── With the rich-text editor');
        ({ page, errors } = await setup(browser, { tinymce: true }));
        await render(page);
        await openEdit(page, 1);
        await page.waitForTimeout(50);
        check(await page.evaluate(() => window.__tinyInits) === 1, '6.1 the editor starts once when the modal opens');
        check(await page.evaluate(() => window.__tinyEditor.getContent()) === '<p>Tomorrow 9-5</p>', '6.2 and is filled with the announcement\'s content');
        await page.evaluate(() => window.__tinyEditor.setContent('<p>Edited in the editor</p>'));
        await page.click('#announcement-publish-btn');
        await page.waitForFunction(() => window.__routed > 0);
        s = await calls(page, 'save_announcement');
        check(s[0].payload.content === '<p>Edited in the editor</p>', '6.3 the editor\'s content is what is sent', s[0].payload.content);
        await page.evaluate(() => { App.announcementsState.allData = []; });
        await render(page);
        await openEdit(page, 1);
        await page.waitForTimeout(50);
        check(await page.evaluate(() => window.__tinyInits) === 2, '6.4 opening it again after a reload starts the editor once more, not twice');
        check(errors.length === 0, '6.5 no script errors', errors.join(' | '));
        await page.context().close();
    } finally {
        await browser.close();
    }
    console.log(`\nResults: ${passed} / ${passed + failed} passed`);
    if (failed) { console.log('\nFailures:\n - ' + failures.join('\n - ')); process.exit(1); }
})().catch((e) => { console.error(e); process.exit(2); });
