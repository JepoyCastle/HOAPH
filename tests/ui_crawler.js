/**
 * ui_crawler.js — Aggressive Playwright UI crawler for the HOA SPA.
 *
 * Logs in, navigates every route, aggressively clicks all interactive
 * elements (tabs, accordion, filter/view buttons, modals), collects every
 * browser console error and uncaught exception, and writes them to
 * tests/ui_console_errors.txt.
 *
 * Run: node tests/ui_crawler.js
 */

'use strict';

const { chromium } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

// ── Config ────────────────────────────────────────────────────────────────────
const BASE_URL  = process.env.HOAPH_CRAWL_URL || 'http://localhost/hoaph/app/';
const USERNAME  = process.env.HOAPH_CRAWL_USER || 'admin';
const PASSWORD  = 'Demo1234';
const OUT_FILE  = path.join(__dirname, 'ui_console_errors.txt');
const PAUSE_MS  = 1200;   // ms to wait after navigation / after each click
const CLICK_PAUSE_MS = 300; // ms between individual clicks

// All navigable SPA routes (from the router switch in app.js)
const ROUTES = [
    'dashboard',
    'reports',
    'properties',
    'weekly_reports',
    'owners',
    'tenants',
    'users',
    'payments',
    'payment_proofs',
    'invoices',
    'products_services',
    'discount_rules',
    'dues_matrix',
    'bulk_dues',
    'profile',
    'announcements',
    'events',
    'communications',
    'violations',
    'documents',
    'stickers',
    'concerns',
    'expenses',
    'budget',
    'chart_of_accounts',
    'journal_entries',
    'fund_transfers',
    'transaction_history',
    'financial_reports',
    'budget_variance',
    'reconciliation',
    'audit_reports',
    'refunds',
    'bookings',
    'gate_passes',
    'facilities',
    'dhsud_reports',
    'audit_log',
    'delinquency_history',
    'maintenance',
    'guard_accounts',
    'portal_users',
    'letter_templates',
    'module_management',
    'backup_export',
    'portal_editor',
    'feature_roadmap',
    'construction_permits',
    'tenant_health',
    'approval_inbox',
    'impersonation',
    'bank_reconciliation',
    'dashboard_designer',
    'workflow_builder',
    'inventory',
    'rentals',
    'audit_center',
    'settings',
];

// Selectors for elements to try clicking (non-destructive)
const SAFE_CLICK_SELECTORS = [
    // Bootstrap tabs / pills
    '[data-bs-toggle="tab"]:visible',
    '[data-bs-toggle="pill"]:visible',
    // Accordion / collapse
    '[data-bs-toggle="collapse"]:visible',
    '.accordion-button:visible',
    // Filter / view / search / refresh / export buttons
    // Exclude anything containing a destructive keyword
    'button.btn:not([class*="danger"]):not([class*="warning"]):visible',
    'a.btn:not([class*="danger"]):not([class*="warning"]):visible',
    // Sidebar nav links (non-locked)
    '.sidebar a.nav-link:not([data-locked]):visible',
    // Pagination
    '.pagination .page-link:visible',
    // Dropdown toggles (not action dropdowns)
    '[data-bs-toggle="dropdown"]:visible',
    // Any visible card-header click targets
    '.card-header button:visible',
    '.card-header a:visible',
];

// Words in button text/id/class that signal destructive or auth-altering actions
const DESTRUCTIVE_PATTERNS = [
    /\bdelet/i, /\bremov/i, /\bvoid/i, /\bcancel\b/i,
    /\bpurge/i, /\bdrop\b/i, /\bwipe\b/i, /\breset\b/i,
    /\bsign.?out/i, /\blogout/i, /\bsignout/i,
    /\bpay\s*(now|dues)/i, /\bsubmit\b/i,
    /\bforce.?change/i,
];

/**
 * Returns true if a locator handle looks destructive based on its
 * text content, id, or aria-label.
 */
async function isDestructive(el) {
    try {
        const [text, id, ariaLabel, cls] = await Promise.all([
            el.textContent().catch(() => ''),
            el.getAttribute('id').catch(() => ''),
            el.getAttribute('aria-label').catch(() => ''),
            el.getAttribute('class').catch(() => ''),
        ]);
        const combined = `${text} ${id} ${ariaLabel} ${cls}`.toLowerCase();
        return DESTRUCTIVE_PATTERNS.some(p => p.test(combined));
    } catch {
        return false;
    }
}

// ── Main ──────────────────────────────────────────────────────────────────────

async function main() {
    console.log('▶ Launching Chromium…');
    const browser = await chromium.launch({
        headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage'],
    });
    const context = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        ignoreHTTPSErrors: true,
    });
    const page = await context.newPage();

    /** @type {Array<{route: string, url: string, level: string, message: string, location?: string, stack?: string, time: string}>} */
    const errors = [];

    const recordError = (route, level, message, extra = {}) => {
        errors.push({ route, url: page.url(), level, message, ...extra, time: new Date().toISOString() });
        console.error(`  [${level}] ${message.slice(0, 120)}`);
    };

    page.on('console', msg => {
        const lvl = msg.type();
        if (lvl === 'error' || lvl === 'warning') {
            const loc = msg.location();
            const locStr = loc ? `${loc.url}:${loc.lineNumber}:${loc.columnNumber}` : '';
            recordError(currentRoute, lvl.toUpperCase(), msg.text(), { location: locStr });
        }
    });

    page.on('pageerror', err => {
        recordError(currentRoute, 'UNCAUGHT', err.message, { stack: err.stack || '' });
    });

    page.on('requestfailed', req => {
        // Only flag failed requests for same-origin API/PHP calls
        if (req.url().includes('localhost') || req.url().includes('127.0.0.1') || req.url().includes('.hoaph.site')) {
            const errText = req.failure()?.errorText || '';
            // Ignore SSE long-poll cancellation — EventSource is intentionally
            // closed when navigating between routes; the resulting ERR_ABORTED
            // is not a real failure.
            if (req.url().includes('/sse.php') && errText === 'net::ERR_ABORTED') return;
            recordError(currentRoute, 'NET_FAIL', `${req.method()} ${req.url()} — ${errText}`);
        }
    });

    let currentRoute = 'login';

    // ── 1. Login ──────────────────────────────────────────────────────────────
    console.log('\n▶ Navigating to app…');
    await page.goto(BASE_URL, { waitUntil: 'domcontentloaded', timeout: 30000 });
    await page.waitForSelector('#login-form', { state: 'visible', timeout: 15000 });

    await page.fill('#username', USERNAME);
    await page.fill('#password', PASSWORD);
    await page.click('button[type="submit"].btn-login');

    console.log('▶ Waiting for dashboard…');
    try {
        await page.waitForFunction(
            () => window.location.hash.includes('dashboard') || document.querySelector('main') !== null,
            { timeout: 15000 }
        );
    } catch {
        recordError('login', 'ERROR', 'Login did not redirect to dashboard within 15 s');
    }
    await page.waitForTimeout(PAUSE_MS);
    console.log('  ✓ Logged in');

    // ── 2. Walk every route ───────────────────────────────────────────────────
    for (const route of ROUTES) {
        currentRoute = route;
        console.log(`\n▶ Route: ${route}`);

        // Hard cap the entire route to 30s to avoid hangs on slow renders
        const routeStart = Date.now();
        const ROUTE_BUDGET_MS = 30000;
        const overBudget = () => (Date.now() - routeStart) > ROUTE_BUDGET_MS;

        await page.evaluate(r => { window.location.hash = `#/${r}`; }, route);
        await page.waitForTimeout(PAUSE_MS);

        // If a modal from the previous route is still open, close it
        const openModal = await page.$('.modal.show');
        if (openModal) {
            try {
                const closeBtn = await openModal.$('[data-bs-dismiss="modal"], .btn-close');
                if (closeBtn) await closeBtn.click();
                await page.waitForTimeout(300);
            } catch { /* ignore */ }
        }

        // ── 2a. Click interactive elements on this route ──────────────────────
        // Collect all candidate elements in one pass.
        // Coverage: tabs, accordions, pagination, all .btn buttons/links,
        // header icon buttons (search, bell, QR, theme), the user-avatar
        // dropdown (so its menu items render and any onclick fires), sidebar
        // group toggles, and the sidebar nav links themselves.
        const handles = await page.$$([
            '[data-bs-toggle="tab"]',
            '[data-bs-toggle="pill"]',
            '[data-bs-toggle="collapse"]',
            '[data-bs-toggle="dropdown"]',
            '.accordion-button',
            '.pagination .page-link',
            '.card-header button',
            '.card-header a',
            'button.btn',
            'a.btn',
            // Header chrome (some lack .btn modifier classes)
            'header.header button',
            'header.header a',
            // Sidebar
            '.sidebar a.nav-link',
            '.sidebar .sidebar-group-toggle',
            // Dropdown menu items revealed after a dropdown toggle
            '.dropdown-menu.show .dropdown-item',
        ].join(', '));

        for (const el of handles) {
            if (overBudget()) { console.log('  ⏱ route over 30s budget — moving on'); break; }
            try {
                const visible = await el.isVisible();
                if (!visible) continue;
                if (await isDestructive(el)) continue;

                // Don't re-click logout-adjacent links
                const href = await el.getAttribute('href').catch(() => '');
                if (href && /logout|signout/i.test(href)) continue;

                await el.scrollIntoViewIfNeeded();
                await el.click({ timeout: 3000, force: false });
                await page.waitForTimeout(CLICK_PAUSE_MS);

                // If clicking opened a modal, record it then close
                const modal = await page.$('.modal.show');
                if (modal) {
                    await page.waitForTimeout(300);
                    const close = await modal.$('[data-bs-dismiss="modal"], .btn-close');
                    if (close) { await close.click(); await page.waitForTimeout(200); }
                }
            } catch { /* element gone / stale / off-screen — skip */ }
        }

        console.log(`  ✓ Done (${handles.length} candidates clicked)`);

        // Progressive flush so partial results survive a hang
        try {
            const partial = [
                `UI Crawl IN PROGRESS — last route: ${route} @ ${new Date().toISOString()}`,
                `Errors so far: ${errors.length}`,
                '='.repeat(80),
                ...errors.map(e => `[${e.level}] ${e.route}: ${e.message}${e.location ? ' @ ' + e.location : ''}`),
            ].join('\n');
            fs.writeFileSync(OUT_FILE, partial, 'utf8');
        } catch { /* ignore */ }
    }

    // ── 3. Also probe the settings sub-views ──────────────────────────────────
    currentRoute = 'settings';
    console.log('\n▶ Probing settings tabs…');
    await page.evaluate(() => { window.location.hash = '#/settings'; });
    await page.waitForTimeout(PAUSE_MS * 2);
    const settingsTabs = await page.$$('[data-bs-toggle="tab"], [data-bs-toggle="pill"]');
    for (const tab of settingsTabs) {
        try {
            if (await tab.isVisible()) await tab.click({ timeout: 2000 });
            await page.waitForTimeout(CLICK_PAUSE_MS);
        } catch { /* skip */ }
    }

    // ── 4. Write output ───────────────────────────────────────────────────────
    await browser.close();

    if (errors.length === 0) {
        const msg = `UI Crawl completed ${new Date().toISOString()} — NO errors found.\n`;
        fs.writeFileSync(OUT_FILE, msg, 'utf8');
        console.log(`\n✅ No errors found. Report: ${OUT_FILE}`);
    } else {
        const lines = [
            `UI Crawl completed ${new Date().toISOString()}`,
            `Total errors/warnings: ${errors.length}`,
            '='.repeat(80),
            '',
        ];

        // Group by route for readability
        const byRoute = {};
        for (const e of errors) {
            (byRoute[e.route] = byRoute[e.route] || []).push(e);
        }

        for (const [route, errs] of Object.entries(byRoute)) {
            lines.push(`\n## Route: ${route}  (${errs.length} issue(s))`);
            lines.push('-'.repeat(60));
            for (const e of errs) {
                lines.push(`[${e.level}] ${e.time}`);
                lines.push(`  URL:     ${e.url}`);
                lines.push(`  Message: ${e.message}`);
                if (e.location) lines.push(`  Source:  ${e.location}`);
                if (e.stack)    lines.push(`  Stack:   ${e.stack.split('\n').slice(0, 4).join('\n           ')}`);
                lines.push('');
            }
        }

        fs.writeFileSync(OUT_FILE, lines.join('\n'), 'utf8');
        console.log(`\n⚠ ${errors.length} issue(s) recorded → ${OUT_FILE}`);
    }
}

main().catch(err => {
    console.error('Fatal:', err);
    process.exit(1);
});
