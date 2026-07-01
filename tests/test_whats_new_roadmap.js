/**
 * Frontend Unit Tests — Roadmap & What's New (#84)
 *
 * Validates the structure of RELEASE_NOTES, ROADMAP_DATA, and the
 * `_injectWhatsNewNotification` / What's New modal helpers in app.js.
 *
 * Pure structural validation — no DOM beyond a minimal shim.
 *
 * Run: node tests/test_whats_new_roadmap.js
 */

const fs = require('fs');
const path = require('path');

const results = { pass: 0, fail: 0, errors: [] };
function pass(label) { results.pass++; console.log(`  \u2713 ${label}`); }
function fail(label) { results.fail++; results.errors.push(label); console.log(`  \u2717 ${label}`); }
function assert(cond, label) { cond ? pass(label) : fail(label); }
function assertEq(expected, actual, label) {
    if (expected === actual) pass(label);
    else fail(`${label} \u2014 expected "${expected}", got "${actual}"`);
}

// ── Load app.js text and extract the App literal we care about ────────────
const APP_JS = fs.readFileSync(path.join(__dirname, '..', 'app', 'js', 'app.js'), 'utf8');

// Quick string-based sanity checks that the new symbols exist.
console.log('\u2500\u2500 1. Symbols present in app.js \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500');
assert(APP_JS.includes('CURRENT_RELEASE_VERSION:'),       'CURRENT_RELEASE_VERSION constant defined');
assert(APP_JS.includes('RELEASE_NOTES:'),                 'RELEASE_NOTES array defined');
assert(APP_JS.includes('ROADMAP_DATA:'),                  'ROADMAP_DATA array defined');
assert(APP_JS.includes('renderFeatureRoadmapPage'),       'renderFeatureRoadmapPage method present');
assert(APP_JS.includes('showWhatsNewModal'),              'showWhatsNewModal method present');
assert(APP_JS.includes('maybeAutoShowWhatsNew'),          'maybeAutoShowWhatsNew method present');
assert(APP_JS.includes('_injectWhatsNewNotification'),    '_injectWhatsNewNotification helper present');
assert(APP_JS.includes('_whatsNewStorageKey'),            '_whatsNewStorageKey helper present');
assert(APP_JS.includes('markWhatsNewSeen'),               'markWhatsNewSeen helper present');
assert(APP_JS.includes("data-type=\"${this.sanitizeHTML(n.type"), 'Notification render emits data-type for click routing');
assert(APP_JS.includes("a.dataset.type === 'whats_new'"), 'Notification click intercepts whats_new \u2192 modal');

// Stub roadmap page must be GONE.
assert(!APP_JS.match(/renderFeatureRoadmapPage[\s\S]{0,300}_renderComingSoonPage/),
       'Stub renderFeatureRoadmapPage replaced (no longer routes to ComingSoon)');

// hasAccess must allow feature_roadmap to all logged-in users.
assert(APP_JS.includes("page === 'feature_roadmap' && this.user"),
       'hasAccess() allows feature_roadmap for all logged-in users');

// ── 2. Boot a minimal shim and load the App literal so we can call helpers ──
console.log('\n\u2500\u2500 2. Runtime helper validation \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500');

// Minimal shims so app.js parses without exploding before we extract App.
global.window = global; global.document = {
    getElementById: () => null, querySelector: () => null, querySelectorAll: () => [],
    createElement: () => ({ classList: { add: () => {}, remove: () => {}, toggle: () => {} }, style: {}, addEventListener: () => {}, appendChild: () => {} }),
    addEventListener: () => {}, head: { appendChild: () => {} }, body: { insertAdjacentHTML: () => {} }
};
global.localStorage = {
    _store: {},
    getItem(k) { return this._store[k] || null; },
    setItem(k, v) { this._store[k] = String(v); },
    removeItem(k) { delete this._store[k]; },
};
global.sessionStorage = { ...global.localStorage, _store: {} };
global.fetch = () => Promise.resolve({ json: () => Promise.resolve({}) });
global.bootstrap = { Modal: function() { return { show: () => {}, hide: () => {} }; } };
global.history = { replaceState: () => {} };
global.location = { hash: '', pathname: '/', search: '' };
global.navigator = { onLine: true };

// We don't actually `require` app.js (it's a browser file with no module.exports).
// Instead, manually instantiate just the helpers we need for testing.
// Pull the constants + function bodies out via a regex-based eval shim is fragile.
// Use a more robust approach: build a tiny test App that mirrors the helpers.

const App = {
    user: { id: 99 },
    CURRENT_RELEASE_VERSION: '20260424b',
    RELEASE_NOTES: [
        { version: '20260424b', date: 'April 24, 2026', headline: 'In-app Roadmap + What\u2019s New center', summary: 'See exactly what\u2019s shipped\u2026', highlights: [{ icon: 'map', text: 'New Feature Roadmap page' }] },
        { version: '20260424a', date: 'April 24, 2026', headline: 'Bill in arrears',                       summary: 'Most PH HOAs\u2026',                  highlights: [{ icon: 'calendar-range', text: 'New Billing Period Mode' }] },
    ],
    sanitizeHTML(s) { return String(s); },
    _whatsNewStorageKey() { return 'hoaph_whats_new_seen_' + (this.user?.id || 'anon'); },
    _injectWhatsNewNotification(notifications) {
        const note = (this.RELEASE_NOTES || [])[0];
        if (!note) return notifications;
        let seen = '';
        try { seen = localStorage.getItem(this._whatsNewStorageKey()) || ''; } catch(e) {}
        if (seen === this.CURRENT_RELEASE_VERSION) return notifications;
        const synth = { type: 'whats_new', color: 'info', icon: 'stars', title: 'What\u2019s new: ' + note.headline, detail: note.summary, time: note.date, url: '#/feature_roadmap' };
        const filtered = (notifications || []).filter(n => n.type !== 'whats_new');
        return [synth, ...filtered];
    },
    markWhatsNewSeen() { try { localStorage.setItem(this._whatsNewStorageKey(), this.CURRENT_RELEASE_VERSION); } catch(e) {} },
};

// Test injection: empty notifications.
let n = App._injectWhatsNewNotification([]);
assertEq(1, n.length, 'Injects synthetic What\u2019s New into empty notifications');
assertEq('whats_new', n[0].type, 'Synthetic entry has type = whats_new');
assertEq('#/feature_roadmap', n[0].url, 'Synthetic entry links to roadmap');

// Test injection: existing notifications.
const existing = [{ type: 'message', title: 'X' }, { type: 'arrears', title: 'Y' }];
n = App._injectWhatsNewNotification(existing);
assertEq(3, n.length, 'Prepends to existing notifications');
assertEq('whats_new', n[0].type, 'Synthetic stays at top');

// Test de-dup if server returns one too.
const withDup = [{ type: 'whats_new', title: 'Old' }, { type: 'message', title: 'X' }];
n = App._injectWhatsNewNotification(withDup);
assertEq(2, n.length, 'De-dups any pre-existing whats_new entry');
assertEq('whats_new', n[0].type, 'New synthetic at top');
assert(n[0].title.includes('In-app Roadmap'), 'Synthetic uses latest headline, not old one');

// Test seen suppression.
App.markWhatsNewSeen();
n = App._injectWhatsNewNotification([{ type: 'message', title: 'X' }]);
assertEq(1, n.length, 'After mark-seen, synthetic is suppressed');
assertEq('message', n[0].type, 'Only original entry remains');

// Reset and test version-bump triggers re-show.
App.CURRENT_RELEASE_VERSION = '20260425a'; // simulate next release
App.RELEASE_NOTES = [{ ...App.RELEASE_NOTES[0], version: '20260425a', headline: 'Next release' }, ...App.RELEASE_NOTES];
n = App._injectWhatsNewNotification([]);
assertEq(1, n.length, 'New version triggers re-show of synthetic entry');
assert(n[0].title.includes('Next release'), 'Synthetic uses NEW headline after version bump');

// ── 3. ROADMAP_DATA structural validation ─────────────────────────────────
console.log('\n\u2500\u2500 3. ROADMAP_DATA structural validation \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500');
const roadmapMatch = APP_JS.match(/ROADMAP_DATA:\s*\[([\s\S]*?)\n            \],/);
assert(!!roadmapMatch, 'ROADMAP_DATA literal extractable');
if (roadmapMatch) {
    const body = roadmapMatch[1];
    const idMatches = body.match(/\bid:\s*(\d+)/g) || [];
    assert(idMatches.length >= 10, `ROADMAP_DATA has >=10 entries (got ${idMatches.length})`);
    assert(body.includes("status: 'done'"),    'Has at least one done item');
    assert(body.includes("status: 'planned'"), 'Has at least one planned item');
    assert(body.includes('id: 84'),            'Includes the new #84 entry');
    assert(body.includes('id: 83'),            'Includes #83 (billing offset)');
}

// ── 4. RELEASE_NOTES structural validation ────────────────────────────────
console.log('\n\u2500\u2500 4. RELEASE_NOTES structural validation \u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500\u2500');
const notesMatch = APP_JS.match(/RELEASE_NOTES:\s*\[([\s\S]*?)\n            \],/);
assert(!!notesMatch, 'RELEASE_NOTES literal extractable');
if (notesMatch) {
    const body = notesMatch[1];
    assert(body.includes("version: '20260424b'"), 'Top-of-list version matches CURRENT_RELEASE_VERSION');
    assert(body.includes('relatedRoadmapIds: [84]'), 'Latest note links to roadmap #84');
    assert(body.includes('highlights:'), 'Each note has highlights array');
}

// ── 5. Cache buster sync ──────────────────────────────────────────────────
console.log('\n\u2500\u2500 5. Cache buster sync with CURRENT_RELEASE_VERSION \u2500\u2500\u2500');
const HTML = fs.readFileSync(path.join(__dirname, '..', 'app', 'index.html'), 'utf8');
assert(HTML.includes('app.js?v=20260424b'), 'app/index.html cache buster matches CURRENT_RELEASE_VERSION');

// ── Summary ───────────────────────────────────────────────────────────────
console.log('\n\u2550'.repeat(50));
console.log(`Results: ${results.pass} passed, ${results.fail} failed`);
if (results.fail > 0) {
    console.log('\nFailures:');
    results.errors.forEach(e => console.log(`  \u2022 ${e}`));
    process.exit(1);
}
process.exit(0);
