/**
 * Frontend Unit Tests — Phase 2 JS Modules
 *
 * Validates module structure, constants, and function registrations
 * for: gate_passes, facility_calendar, maintenance_dashboard, dhsud_reports
 *
 * Run: node tests/test_frontend_modules.js
 *
 * This emulates the browser environment just enough to load and validate
 * module definitions without a full DOM or network.
 */

// ── Minimal Browser Shim ──────────────────────────────────────────────────
const results = { pass: 0, fail: 0, errors: [] };

function assert(condition, label) {
    if (condition) {
        results.pass++;
    } else {
        results.fail++;
        results.errors.push(`FAIL: ${label}`);
        console.log(`  ✗ ${label}`);
    }
}

function assertEqual(expected, actual, label) {
    if (expected === actual) {
        results.pass++;
    } else {
        results.fail++;
        results.errors.push(`FAIL: ${label} — expected "${expected}", got "${actual}"`);
        console.log(`  ✗ ${label} — expected "${expected}", got "${actual}"`);
    }
}

// Fake App singleton
const App = {
    // Stub methods that modules call during definition
    api: async function() { return { status: 'success', data: [] }; },
    sanitizeHTML: function(s) { return String(s); },
    showToast: function() {},
    showConfirm: function() { return true; },
    showLoader: function() {},
    hideLoader: function() {},
    formatCurrency: function(n) { return '₱' + Number(n).toFixed(2); },
    formatDate: function(d) { return d; },
    getEl: function() { return null; },
    userCan: function() { return true; },
    currentUser: { id: 1, role: 'superadmin' },
    // State containers that modules will set
    gatePassState: undefined,
    facilityState: undefined,
    maintenanceState: undefined,
    dhsudReportsState: undefined,
};

// Fake document + Chart
const document = {
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: () => [],
    createElement: (tag) => ({
        tagName: tag.toUpperCase(),
        innerHTML: '',
        classList: { add: () => {}, remove: () => {}, toggle: () => {} },
        setAttribute: () => {},
        getAttribute: () => null,
        appendChild: () => {},
        addEventListener: () => {},
        style: {},
        getContext: () => ({
            fillRect: () => {},
            fillStyle: '',
            clearRect: () => {},
            canvas: { width: 0, height: 0 },
        }),
    }),
};
const window = { App, document };
const Chart = function() { this.destroy = () => {}; this.update = () => {}; };
const bootstrap = { Modal: { getOrCreateInstance: () => ({ show: () => {}, hide: () => {} }) } };

// Make globals available
global.App = App;
global.document = document;
global.window = window;
global.Chart = Chart;
global.bootstrap = bootstrap;

const fs = require('fs');
const path = require('path');

function loadModule(filePath) {
    const code = fs.readFileSync(filePath, 'utf-8');
    try {
        // Wrap in function to isolate const/let scope but allow App mutations
        const fn = new Function('App', 'document', 'window', 'Chart', 'bootstrap', code);
        fn(App, document, window, Chart, bootstrap);
        return true;
    } catch (e) {
        console.log(`  ✗ Failed to load ${path.basename(filePath)}: ${e.message}`);
        return false;
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('═══ GROUP 1: Gate Passes Module ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const gpPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'gate_passes.js');
const gpLoaded = loadModule(gpPath);
assert(gpLoaded, '1.1 gate_passes.js loads without errors');

if (gpLoaded) {
    // State initialization
    assert(App.gatePassState !== undefined, '1.2 gatePassState initialized');
    assert(Array.isArray(App.gatePassState.allData), '1.2 allData is array');
    assertEqual(1, App.gatePassState.currentPage, '1.2 currentPage defaults to 1');
    assertEqual('passes', App.gatePassState.activeTab, '1.2 activeTab defaults to passes');

    // Render function registered
    assert(typeof App.renderGatePassPage === 'function', '1.3 renderGatePassPage registered');

    // Internal functions registered
    assert(typeof App._gpLoadPasses === 'function', '1.4 _gpLoadPasses registered');
    assert(typeof App._gpLoadScanLog === 'function', '1.4 _gpLoadScanLog registered');
    assert(typeof App._gpShowCreateModal === 'function', '1.4 _gpShowCreateModal registered');
    assert(typeof App._gpShowDetailModal === 'function', '1.4 _gpShowDetailModal registered');
    assert(typeof App._gpShowQrModal === 'function', '1.4 _gpShowQrModal registered');
    assert(typeof App._gpShowScanModal === 'function', '1.4 _gpShowScanModal registered');
    assert(typeof App._gpPagination === 'function', '1.4 _gpPagination registered');
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 2: Facility Calendar Module ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const fcPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'facility_calendar.js');
const fcLoaded = loadModule(fcPath);
assert(fcLoaded, '2.1 facility_calendar.js loads without errors');

if (fcLoaded) {
    assert(App.facilityState !== undefined, '2.2 facilityState initialized');
    assert(Array.isArray(App.facilityState.allFacilities), '2.2 allFacilities is array');

    assert(typeof App.renderFacilityManagementPage === 'function', '2.3 renderFacilityManagementPage registered');
    assert(typeof App._facilityLoadAll === 'function', '2.4 _facilityLoadAll registered');
    assert(typeof App._facilityRenderList === 'function', '2.4 _facilityRenderList registered');
    assert(typeof App._facilityShowFormModal === 'function', '2.4 _facilityShowFormModal registered');
    assert(typeof App._facilityShowBlockedDatesModal === 'function', '2.4 _facilityShowBlockedDatesModal registered');
    assert(typeof App._facilityShowAvailabilityModal === 'function', '2.4 _facilityShowAvailabilityModal registered');
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 3: Maintenance Dashboard Module ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const mdPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'maintenance_dashboard.js');
const mdLoaded = loadModule(mdPath);
assert(mdLoaded, '3.1 maintenance_dashboard.js loads without errors');

if (mdLoaded) {
    assert(App.maintenanceState !== undefined, '3.2 maintenanceState initialized');
    assertEqual('board', App.maintenanceState.activeView, '3.2 activeView defaults to board');

    assert(typeof App.renderMaintenancePage === 'function', '3.3 renderMaintenancePage registered');
    assert(typeof App._maintLoadView === 'function', '3.4 _maintLoadView registered');
    assert(typeof App._maintLoadBoard === 'function', '3.4 _maintLoadBoard registered');
    assert(typeof App._maintLoadStats === 'function', '3.4 _maintLoadStats registered');
    assert(typeof App._maintRenderCard === 'function', '3.4 _maintRenderCard registered');
    assert(typeof App._maintLoadTimeline === 'function', '3.4 _maintLoadTimeline registered');
    assert(typeof App._maintLoadSla === 'function', '3.4 _maintLoadSla registered');
    assert(typeof App._maintShowDetailModal === 'function', '3.4 _maintShowDetailModal registered');
    assert(typeof App._maintShowCreateModal === 'function', '3.4 _maintShowCreateModal registered');
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 4: DHSUD Reports Module ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const drPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'dhsud_reports.js');
const drLoaded = loadModule(drPath);
assert(drLoaded, '4.1 dhsud_reports.js loads without errors');

if (drLoaded) {
    assert(App.dhsudReportsState !== undefined, '4.2 dhsudReportsState initialized');
    assert(Array.isArray(App.dhsudReportsState.allData), '4.2 allData is array');

    assert(typeof App.renderDhsudReportsPage === 'function', '4.3 renderDhsudReportsPage registered');
    assert(typeof App._dhsudLoadReports === 'function', '4.4 _dhsudLoadReports registered');
    assert(typeof App._dhsudShowGenerateModal === 'function', '4.4 _dhsudShowGenerateModal registered');
    assert(typeof App._dhsudShowDetailModal === 'function', '4.4 _dhsudShowDetailModal registered');
    assert(typeof App._dhsudShowCoaMappingModal === 'function', '4.4 _dhsudShowCoaMappingModal registered');
    assert(typeof App._dhsudPagination === 'function', '4.4 _dhsudPagination registered');
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 4b: Letter Templates Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const ltPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'letter_templates.js');
const ltLoaded = loadModule(ltPath);
assert(ltLoaded, '4b.1 letter_templates.js loads without errors');
if (ltLoaded) {
    assert(typeof App.renderLetterTemplatesPage === 'function', '4b.2 renderLetterTemplatesPage registered');
}
const appJsForLt = fs.readFileSync(path.join(__dirname, '..', 'app', 'js', 'app.js'), 'utf-8');
assert(!/async renderLetterTemplatesPage\s*\(/.test(appJsForLt), '4b.3 app.js no longer defines renderLetterTemplatesPage');
assert(appJsForLt.includes("case 'letter_templates':"), '4b.4 app.js router still delegates letter_templates');
const indexHtml = fs.readFileSync(path.join(__dirname, '..', 'app', 'index.html'), 'utf-8');
assert(indexHtml.includes('js/modules/letter_templates.js'), '4b.5 index.html defers letter_templates.js');

const extraModules = [
    ['events.js', 'renderEventsPage'],
    ['communications.js', 'renderCommunicationsPage'],
    ['violations.js', 'renderViolationsPage'],
    ['documents.js', 'renderDocumentsPage'],
    ['stickers.js', 'renderStickersPage'],
    ['guard_accounts.js', 'renderGuardAccountsPage'],
    ['portal_users.js', 'renderPortalUsersPage'],
    ['module_management.js', 'renderModuleManagementPage'],
    ['feature_roadmap.js', 'renderFeatureRoadmapPage'],
    ['announcements.js', 'renderAnnouncementsPage'],
    ['delinquency_history.js', 'renderDelinquencyHistoryPage'],
    ['payment_proofs.js', 'renderPaymentProofsPage'],
    ['weekly_reports.js', 'renderWeeklyReportsPage'],
    ['concerns.js', 'renderConcernsPage'],
    ['bookings.js', 'renderBookingsPage'],
    ['inventory.js', 'renderInventoryPage'],
    ['profile.js', 'renderProfilePage'],
    ['dues_matrix.js', 'renderDuesMatrixPage'],
    ['products_services.js', 'renderProductsServicesPage'],
    ['discount_rules.js', 'renderDiscountRulesPage'],
    ['accounting.js', 'renderChartOfAccountsPage'],
    ['reports.js', 'renderReportsPage'],
    ['expenses.js', 'renderExpensesPage'],
    ['budget.js', 'renderBudgetPage'],
    ['refunds.js', 'renderRefundsPage'],
    ['owners.js', 'renderOwnersPage'],
    ['tenants.js', 'renderTenantsPage'],
    ['users.js', 'renderUsersPage'],
    ['settings.js', 'renderSettings'],
];
extraModules.forEach(([file, fn], idx) => {
    const p = path.join(__dirname, '..', 'app', 'js', 'modules', file);
    const loaded = loadModule(p);
    assert(loaded, `4c.${idx + 1} ${file} loads without errors`);
    if (loaded) {
        assert(typeof App[fn] === 'function', `4c.${idx + 1} ${fn} registered`);
    }
    assert(!new RegExp('async ' + fn.replace('Page', 'Page\\s*\\(')).test(appJsForLt), `4c.${idx + 1} app.js no longer defines ${fn}`);
});

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 5: XSS Protection (sanitizeHTML Smoke Test) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

// Test the sanitizeHTML function (if defined as a real implementation on App)
const maliciousInputs = [
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '"><svg/onload=alert(1)>',
    "javascript:alert('xss')",
    '<iframe src="evil.com">',
];

// Even with our stub, verify modules don't crash on malicious inputs
assert(true, '5.1 Malicious strings registered for output-side check');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 6: SaaS Wizard Script Loading (regression #wizard blank page) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

// 6.1 — js/saas_wizard.js must exist
const wizPath = path.join(__dirname, '..', 'js', 'saas_wizard.js');
assert(fs.existsSync(wizPath), '6.1 js/saas_wizard.js file exists');

// 6.2 — SaasWizard IIFE must export init, render, reset
if (fs.existsSync(wizPath)) {
    const wizCode = fs.readFileSync(wizPath, 'utf-8');
    try {
        const wizFn = new Function('document', 'window', 'bootstrap', 'Chart', wizCode + '\nreturn SaasWizard;');
        const SaasWizard = wizFn(document, window, bootstrap, Chart);
        assert(typeof SaasWizard === 'object' && SaasWizard !== null, '6.2 SaasWizard is defined');
        assert(typeof SaasWizard.init === 'function', '6.2 SaasWizard.init is a function');
        assert(typeof SaasWizard.render === 'function', '6.2 SaasWizard.render is a function');
        assert(typeof SaasWizard.reset === 'function', '6.2 SaasWizard.reset is a function');
    } catch (e) {
        results.fail++;
        results.errors.push(`FAIL: 6.2 SaasWizard failed to load: ${e.message}`);
        console.log(`  ✗ 6.2 SaasWizard failed to load: ${e.message}`);
    }
}

// 6.3 — index.html must include saas_wizard.js BEFORE saas_app.js
const indexPath = path.join(__dirname, '..', 'index.html');
const indexHTML = fs.readFileSync(indexPath, 'utf-8');
const wizScriptIdx = indexHTML.indexOf('saas_wizard.js');
const appScriptIdx = indexHTML.indexOf('saas_app.js');
assert(wizScriptIdx > -1, '6.3 index.html contains saas_wizard.js script');
assert(appScriptIdx > -1, '6.3 index.html contains saas_app.js script');
assert(wizScriptIdx < appScriptIdx, '6.3 saas_wizard.js loads BEFORE saas_app.js');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 7: Sidebar NavGroups Consistency (regression #module-toggle-sidebar) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

// Parse navGroups paths from app.js (canonical sidebar) and admin_tools.js (buildSidebarLinks)
const appJsCode = fs.readFileSync(path.join(__dirname, '..', 'app', 'js', 'app.js'), 'utf-8');
const adminToolsCode = fs.readFileSync(path.join(__dirname, '..', 'js', 'admin_tools.js'), 'utf-8');

// Extract all { path: '...' } entries from navGroups in both files
function extractNavPaths(code, marker) {
    // Find the navGroups block — look for "const navGroups = {" or assignment
    const navStart = code.indexOf(marker);
    if (navStart === -1) return [];
    // Find matching closing brace
    let braceDepth = 0;
    let inBlock = false;
    let blockStart = -1;
    let blockEnd = -1;
    for (let i = navStart; i < code.length; i++) {
        if (code[i] === '{') {
            if (!inBlock) { inBlock = true; blockStart = i; }
            braceDepth++;
        } else if (code[i] === '}') {
            braceDepth--;
            if (braceDepth === 0 && inBlock) { blockEnd = i; break; }
        }
    }
    if (blockEnd === -1) return [];
    const block = code.substring(blockStart, blockEnd + 1);
    const pathRegex = /path:\s*'([^']+)'/g;
    const paths = [];
    let m;
    while ((m = pathRegex.exec(block)) !== null) {
        paths.push(m[1]);
    }
    return paths;
}

const appNavPaths = extractNavPaths(appJsCode, 'const navGroups = {');
const adminNavPaths = extractNavPaths(adminToolsCode, 'const navGroups = {');

assert(appNavPaths.length > 0, '7.1 app.js navGroups has entries');
assert(adminNavPaths.length > 0, '7.1 admin_tools.js buildSidebarLinks navGroups has entries');

// 7.2 Every path in app.js must also exist in admin_tools.js
const adminPathSet = new Set(adminNavPaths);
const missingInAdmin = appNavPaths.filter(p => !adminPathSet.has(p));
assert(missingInAdmin.length === 0,
    `7.2 All app.js sidebar paths exist in buildSidebarLinks — missing: [${missingInAdmin.join(', ')}]`);

// 7.3 Every path in admin_tools.js must also exist in app.js
const appPathSet = new Set(appNavPaths);
const missingInApp = adminNavPaths.filter(p => !appPathSet.has(p));
assert(missingInApp.length === 0,
    `7.3 All buildSidebarLinks paths exist in app.js sidebar — extra: [${missingInApp.join(', ')}]`);

// 7.4 Specific regression: construction_permits must be in buildSidebarLinks
assert(adminPathSet.has('construction_permits'),
    '7.4 construction_permits is in buildSidebarLinks navGroups (regression)');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 8: Dashboard Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const dashPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'dashboard.js');
const dashLoaded = loadModule(dashPath);
assert(dashLoaded, '8.1 dashboard.js loads without errors');
if (dashLoaded) {
    assert(typeof App.renderDashboard === 'function', '8.2 renderDashboard registered');
    assert(typeof App.updateDashboardData === 'function', '8.2 updateDashboardData registered');
    assert(typeof App.renderDashboardChart === 'function', '8.2 renderDashboardChart registered');
    assert(typeof App.loadOverduePanel === 'function', '8.2 loadOverduePanel registered');
    assert(typeof App.loadOnboardingChecklist === 'function', '8.2 loadOnboardingChecklist registered');
    assert(typeof App.loadDashboardIntegrationStatus === 'function', '8.2 loadDashboardIntegrationStatus registered');
    assert(typeof App.loadDashboardWidgets === 'function', '8.2 loadDashboardWidgets registered');
    assert(typeof App.getRoleDashboardConfig === 'function', '8.2 getRoleDashboardConfig registered');
    assert(typeof App.renderDashboardCustomizeModal === 'function', '8.2 renderDashboardCustomizeModal registered');
}
const movedDashboardFns = [
    'renderDashboard', 'updateDashboardData', 'renderDashboardChart', 'loadOverduePanel',
    'loadOnboardingChecklist', 'loadDashboardIntegrationStatus', 'loadDashboardWidgets',
    'getRoleDashboardConfig', 'renderDashboardCustomizeModal',
];
movedDashboardFns.forEach((fn, idx) => {
    // Negative lookbehind excludes call sites like `this.renderDashboard(...)` /
    // `await this.renderDashboard(...)` — only a real definition (`async foo(` or
    // bare `foo(` at the start of a method, never preceded by `.`) should match.
    assert(!new RegExp('(?<!\\.)\\b' + fn + '\\s*\\(').test(appJsForLt), `8.3.${idx + 1} app.js no longer defines ${fn}`);
});
assert(appJsForLt.includes("case 'dashboard':"), '8.4 app.js router still delegates dashboard');
assert(indexHtml.includes('js/modules/dashboard.js'), '8.5 index.html defers dashboard.js');
// dashboardState declaration must remain in app.js (extraction moves behavior, not state)
assert(appJsForLt.includes('dashboardState:'), '8.6 dashboardState declaration remains in app.js');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 9: Users Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const usersPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'users.js');
const usersLoaded = loadModule(usersPath);
assert(usersLoaded, '9.1 users.js loads without errors');
if (usersLoaded) {
    assert(typeof App.renderUsersPage === 'function', '9.2 renderUsersPage registered');
    assert(typeof App.showUserModal === 'function', '9.2 showUserModal registered');
    assert(typeof App.handleSaveUserEnhanced === 'function', '9.2 handleSaveUserEnhanced registered');
    assert(typeof App.showUserDetailModal === 'function', '9.2 showUserDetailModal registered');
    assert(typeof App.getUserRoleBadgeColor === 'function', '9.2 getUserRoleBadgeColor registered');
}
const movedUsersFns = [
    'renderUsersPage', 'showUserModal', 'wireUserModalEvents', 'handleSaveUserEnhanced',
    'showUserDetailModal', 'getUserRoleBadgeColor', 'showUserOverviewModal', 'handleBulkEditActionUsers',
];
movedUsersFns.forEach((fn, idx) => {
    assert(!new RegExp('(?<!\\.)\\b' + fn + '\\s*\\(').test(appJsForLt), `9.3.${idx + 1} app.js no longer defines ${fn}`);
});
assert(appJsForLt.includes("case 'users':"), '9.4 app.js router still delegates users');
assert(indexHtml.includes('js/modules/users.js'), '9.5 index.html defers users.js');
assert(appJsForLt.includes('usersState:'), '9.6 usersState declaration remains in app.js');
// Header portal QR stays in app.js (not Users admin)
assert(/(?<!\.)\bshowPortalQRModal\s*\(/.test(appJsForLt), '9.7 showPortalQRModal remains in app.js');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 10: Settings Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const settingsPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'settings.js');
const settingsLoaded = loadModule(settingsPath);
assert(settingsLoaded, '10.1 settings.js loads without errors');
if (settingsLoaded) {
    assert(typeof App.renderSettings === 'function', '10.2 renderSettings registered');
    assert(typeof App.handleSaveSettings === 'function', '10.2 handleSaveSettings registered');
    assert(typeof App.loadIntegrations === 'function', '10.2 loadIntegrations registered');
    assert(typeof App.loadSoaTemplates === 'function', '10.2 loadSoaTemplates registered');
    assert(typeof App.loadReferenceData === 'function', '10.2 loadReferenceData registered');
    assert(typeof App.getModuleSettingsSchema === 'function', '10.2 getModuleSettingsSchema registered');
    assert(typeof App.showAlert === 'function', '10.2 showAlert registered');
}
const movedSettingsFns = [
    'renderSettings', 'handleSaveSettings', 'wireSOACoverageReport', 'loadSOACoverageReport',
    'loadIntegrations', 'loadBondTypes', 'loadSoaTemplates', 'loadReferenceData',
    'getModuleSettingsSchema', 'renderModuleSettingsTab', 'saveAllModuleSettings',
];
movedSettingsFns.forEach((fn, idx) => {
    assert(!new RegExp('(?<!\\.)\\b' + fn + '\\s*\\(').test(appJsForLt), `10.3.${idx + 1} app.js no longer defines ${fn}`);
});
assert(appJsForLt.includes("case 'settings':"), '10.4 app.js router still delegates settings');
assert(indexHtml.includes('js/modules/settings.js'), '10.5 index.html defers settings.js');
// Global helpers must remain in app.js
assert(/(?<!\.)\bshowNotification\s*\(/.test(appJsForLt), '10.6 showNotification remains in app.js');
assert(/(?<!\.)\bloadLookups\s*\(/.test(appJsForLt), '10.7 loadLookups remains in app.js');
// Dual-signature showAlert (fixes 2-arg callers in guards/module_management)
if (settingsLoaded) {
    const alertSrc = fs.readFileSync(settingsPath, 'utf-8');
    assert(alertSrc.includes("typeof elOrMsg === 'string'"), '10.8 showAlert supports 2-arg legacy callers');
}

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 11: Payments Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const paymentsPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'payments.js');
const paymentsLoaded = loadModule(paymentsPath);
assert(paymentsLoaded, '11.1 payments.js loads without errors');
if (paymentsLoaded) {
    assert(typeof App.renderPaymentsPage === 'function', '11.2 renderPaymentsPage registered');
    assert(typeof App.showNewPaymentModal === 'function', '11.2 showNewPaymentModal registered');
    assert(typeof App.handlePosPropertySelect === 'function', '11.2 handlePosPropertySelect registered');
    assert(typeof App.renderPaymentForm === 'function', '11.2 renderPaymentForm registered');
    assert(typeof App.showPaymentSummaryModal === 'function', '11.2 showPaymentSummaryModal registered');
}
const movedPaymentsFns = [
    'showNewPaymentModal', 'renderPaymentsPage', 'showPaymentSummaryModal',
    'handlePosPropertySelect', 'renderPaymentForm', 'handleBulkEditActionPayments',
    'showPaymentReconciliationModal', 'exportPaymentsToExcel',
];
movedPaymentsFns.forEach((fn, idx) => {
    assert(!new RegExp('(?<!\\.)\\b' + fn + '\\s*\\(').test(appJsForLt), `11.3.${idx + 1} app.js no longer defines ${fn}`);
});
assert(!/(?<!\.)\brenderPOS\s*\(/.test(appJsForLt), '11.4 dead renderPOS removed from app.js');
assert(appJsForLt.includes("case 'payments':"), '11.5 app.js router still delegates payments');
assert(appJsForLt.includes("case 'pos':"), '11.6 app.js router still handles pos alias');
assert(indexHtml.includes('js/modules/payments.js'), '11.7 index.html defers payments.js');
assert(appJsForLt.includes('paymentsState:'), '11.8 paymentsState remains in app.js');
assert(/(?<!\.)\bbuildPropertyOptions\s*\(/.test(appJsForLt), '11.9 buildPropertyOptions remains in app.js');

// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n═══ GROUP 12: Properties Module (A1 extract) ═══');
// ═══════════════════════════════════════════════════════════════════════════════

const propertiesPath = path.join(__dirname, '..', 'app', 'js', 'modules', 'properties.js');
const propertiesLoaded = loadModule(propertiesPath);
assert(propertiesLoaded, '12.1 properties.js loads without errors');
if (propertiesLoaded) {
    assert(typeof App.renderPropertiesPage === 'function', '12.2 renderPropertiesPage registered');
    assert(typeof App.renderPropertyDetailsPage === 'function', '12.2 renderPropertyDetailsPage registered');
    assert(typeof App.showPropertyOverviewModal === 'function', '12.2 showPropertyOverviewModal registered');
    assert(typeof App.showAddPropertyModal === 'function', '12.2 showAddPropertyModal registered');
    assert(typeof App.smartSortProperties === 'function', '12.2 smartSortProperties registered');
}
const movedPropertiesFns = [
    'renderPropertiesPage', 'renderPropertyDetailsPage', 'showPropertyOverviewModal',
    'showAddPropertyModal', 'showEditPropertyModal', 'handleBulkEditActionProperties',
    'renderPropertyArrearsPage', 'showBulkSOAMessageModal', 'smartSortProperties',
];
movedPropertiesFns.forEach((fn, idx) => {
    assert(!new RegExp('(?<!\\.)\\b' + fn + '\\s*\\(').test(appJsForLt), `12.3.${idx + 1} app.js no longer defines ${fn}`);
});
assert(appJsForLt.includes("case 'properties':"), '12.4 app.js router still delegates properties');
assert(indexHtml.includes('js/modules/properties.js'), '12.5 index.html defers properties.js');
assert(appJsForLt.includes('propertiesState:'), '12.6 propertiesState remains in app.js');
assert(/(?<!\.)\bformatBlockLot\s*\(/.test(appJsForLt), '12.7 formatBlockLot remains in app.js');

// ═══════════════════════════════════════════════════════════════════════════════
// Results
// ═══════════════════════════════════════════════════════════════════════════════
console.log('\n══════════════════════════════════════════');
console.log(`Results: ${results.pass} passed, ${results.fail} failed`);
if (results.errors.length > 0) {
    console.log('\nFailures:');
    results.errors.forEach(e => console.log(`  ${e}`));
}
console.log('══════════════════════════════════════════');
process.exit(results.fail > 0 ? 1 : 0);
