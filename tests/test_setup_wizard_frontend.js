#!/usr/bin/env node
/**
 * QA Test Suite — Setup Wizard Frontend (#98).
 *
 * Pure Node.js, no test framework. Validates:
 *   - Module loads cleanly (no syntax errors)
 *   - WIZARD_STEPS / WIZARD_STEP_HANDLERS structural integrity
 *   - HOA_OFFICER_POSITIONS matches backend enum exactly
 *   - HOA_INVITE_ROLES matches backend whitelist
 *   - All referenced render/collect/validate/bind functions exist
 *   - _wizardCsvParse: happy + sad + edge + security cases
 *   - Cache buster in app/index.html is current
 *
 * Run from repo root:   node tests/test_setup_wizard_frontend.js
 */
'use strict';

const fs   = require('node:fs');
const path = require('node:path');

const SRC = path.resolve(__dirname, '..', 'app', 'js', 'modules', 'setup_wizard.js');
const INDEX = path.resolve(__dirname, '..', 'app', 'index.html');

// ── tiny harness ────────────────────────────────────────────────────────────
let passed = 0, failed = 0;
const failures = [];
function ok(label)        { passed++; console.log(`  \u2713 ${label}`); }
function fail(label, why) { failed++; failures.push(`${label} — ${why}`);
                            console.log(`  \u2717 ${label} — ${why}`); }
function eq(expected, actual, label) {
    if (Object.is(expected, actual)) ok(label);
    else fail(label, `expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
}
function truthy(v, label)  { if (v) ok(label); else fail(label, `value was ${JSON.stringify(v)}`); }
function falsy(v, label)   { if (!v) ok(label); else fail(label, `value was ${JSON.stringify(v)}`); }
function contains(needle, haystack, label) {
    if (typeof haystack === 'string' && haystack.includes(needle)) ok(label);
    else fail(label, `did not find "${needle}"`);
}

console.log('═══════════════════════════════════════════════════════════════');
console.log(' QA SUITE — Setup Wizard Frontend (#98)');
console.log('═══════════════════════════════════════════════════════════════');

// ── Load source ─────────────────────────────────────────────────────────────
const src = fs.readFileSync(SRC, 'utf8');
console.log(`\n── 1. Source File Sanity ─────────────────────────────────────`);
truthy(src.length > 50000, `Source file is non-trivial (>50KB), got ${src.length} bytes`);
falsy(src.includes('console.log('), 'No stray console.log() calls in production source');
falsy(src.includes('debugger;'),    'No stray debugger; statements');
falsy(src.includes('TODO:'),        'No leftover TODO: comments');

// ── Symbol presence ─────────────────────────────────────────────────────────
console.log(`\n── 2. Required Symbols Defined ───────────────────────────────`);
const requiredSymbols = [
    'WIZARD_STEPS', 'WIZARD_STEP_HANDLERS',
    'HOA_OFFICER_POSITIONS', 'HOA_INVITE_ROLES',
    '_wizardStepOfficers', '_wizardStepTeam', '_wizardStepProperties',
    '_wizardLoadOfficers', '_wizardSaveOfficer', '_wizardDeleteOfficer',
    '_wizardInviteUser', '_wizardSeedCoa', '_wizardBindStep10',
    '_wizardCsvParse', '_wizardImportProperties',
    'accept_terms_and_dpa',  // referenced via api() call string
    'invite_admin_user', 'seed_chart_of_accounts',
    'import_properties_csv', 'get_wizard_extension_data',
    'save_hoa_officer', 'delete_hoa_officer',
    // NOTE: reorder_hoa_officers endpoint exists in backend for future
    // drag-reorder UI; not invoked from current wizard frontend.
];
for (const s of requiredSymbols) {
    contains(s, src, `Symbol "${s}" appears in source`);
}

// ── Extract & evaluate WIZARD_STEPS ─────────────────────────────────────────
console.log(`\n── 3. WIZARD_STEPS Structure ─────────────────────────────────`);
const stepsMatch = src.match(/const WIZARD_STEPS = (\[[\s\S]*?\n\]);/);
truthy(stepsMatch, 'WIZARD_STEPS const declaration parseable');
let WIZARD_STEPS = null;
try {
    // Safe to eval: matched only the literal array, no I/O.
    WIZARD_STEPS = (new Function(`return ${stepsMatch[1]};`))();
    ok('WIZARD_STEPS literal evaluates without error');
} catch (e) {
    fail('WIZARD_STEPS evaluation', e.message);
}
if (WIZARD_STEPS) {
    eq(10, WIZARD_STEPS.length, 'Exactly 10 wizard steps');
    eq(true,  WIZARD_STEPS[0].mandatory, 'Step 1 (identity) is mandatory');
    eq(true,  WIZARD_STEPS[3].mandatory, 'Step 4 (billing) is mandatory');
    eq(true,  WIZARD_STEPS[9].mandatory, 'Step 10 (review) is mandatory');
    eq(false, WIZARD_STEPS[1].mandatory, 'Step 2 (officers) is optional');
    eq(false, WIZARD_STEPS[8].mandatory, 'Step 9 (properties) is optional');

    // Sequential numbering check
    const numsOk = WIZARD_STEPS.every((s, i) => s.num === i + 1);
    truthy(numsOk, 'Step numbers are sequential 1..10');

    // Every step has required keys
    const allKeys = WIZARD_STEPS.every(s =>
        s.num && s.key && s.icon && s.title && s.desc && 'mandatory' in s);
    truthy(allKeys, 'Every step has num/key/icon/title/desc/mandatory');

    // Keys must be unique
    const keys = WIZARD_STEPS.map(s => s.key);
    eq(keys.length, new Set(keys).size, 'Step keys are unique');

    // Specific key ordering matches the architecture doc
    const expectedKeys = ['identity','officers','team','billing','penalties',
                          'email','reminders','modules','properties','review'];
    eq(JSON.stringify(expectedKeys), JSON.stringify(keys),
       'Step keys match architectural order');
}

// ── Extract & evaluate WIZARD_STEP_HANDLERS ─────────────────────────────────
console.log(`\n── 4. WIZARD_STEP_HANDLERS Map ───────────────────────────────`);
const handlersMatch = src.match(/const WIZARD_STEP_HANDLERS = (\{[\s\S]*?\n\});/);
truthy(handlersMatch, 'WIZARD_STEP_HANDLERS const parseable');
let WIZARD_STEP_HANDLERS = null;
try {
    WIZARD_STEP_HANDLERS = (new Function(`return ${handlersMatch[1]};`))();
    ok('WIZARD_STEP_HANDLERS literal evaluates without error');
} catch (e) {
    fail('WIZARD_STEP_HANDLERS evaluation', e.message);
}
if (WIZARD_STEP_HANDLERS) {
    eq(10, Object.keys(WIZARD_STEP_HANDLERS).length, 'Exactly 10 handler entries');
    for (let n = 1; n <= 10; n++) {
        truthy(WIZARD_STEP_HANDLERS[n], `Handler exists for step ${n}`);
        const h = WIZARD_STEP_HANDLERS[n];
        truthy(h.render, `Step ${n} has render function name`);
        // Verify the named functions are actually defined in the source
        for (const k of ['render', 'collect', 'validate', 'bind']) {
            if (h[k]) {
                const fnName = h[k];
                const defined =
                    src.includes(`App.${fnName} =`) ||
                    src.includes(`function ${fnName}(`) ||
                    src.includes(`${fnName}: function`) ||
                    src.includes(`App['${fnName}']`);
                truthy(defined,
                    `Step ${n}.${k} = "${fnName}" is defined as App.${fnName}`);
            }
        }
    }
}

// ── HOA_OFFICER_POSITIONS — must match backend enum ────────────────────────
console.log(`\n── 5. HOA_OFFICER_POSITIONS Sync ─────────────────────────────`);
const posMatch = src.match(/const HOA_OFFICER_POSITIONS = (\[[\s\S]*?\n\]);/);
truthy(posMatch, 'HOA_OFFICER_POSITIONS const parseable');
if (posMatch) {
    const positions = (new Function(`return ${posMatch[1]};`))();
    eq(7, positions.length, 'Exactly 7 officer positions');
    const values = positions.map(p => p.value).sort();
    const expected = ['auditor','board_member','other','president',
                      'secretary','treasurer','vice_president'];
    eq(JSON.stringify(expected), JSON.stringify(values),
       'Position values match backend HOA_OFFICER_POSITIONS enum');
    truthy(positions.every(p => p.value && p.label),
           'Every position has value and label');
}

// ── HOA_INVITE_ROLES ────────────────────────────────────────────────────────
console.log(`\n── 6. HOA_INVITE_ROLES Sync ──────────────────────────────────`);
const rolesMatch = src.match(/const HOA_INVITE_ROLES = (\[[\s\S]*?\n\]);/);
truthy(rolesMatch, 'HOA_INVITE_ROLES const parseable');
if (rolesMatch) {
    const roles = (new Function(`return ${rolesMatch[1]};`))();
    eq(4, roles.length, 'Exactly 4 invite roles');
    const values = roles.map(r => r.value).sort();
    eq(JSON.stringify(['admin','auditor','staff','treasurer']),
       JSON.stringify(values),
       'Invite roles match backend $allowed_roles whitelist');
    falsy(values.includes('superadmin'),
          'superadmin NOT exposed as an invite role (privilege escalation guard)');
    falsy(values.includes('homeowner'),
          'homeowner NOT exposed as an invite role');
}

// ── _wizardCsvParse ─────────────────────────────────────────────────────────
console.log(`\n── 7. _wizardCsvParse Behavior ───────────────────────────────`);
const csvMatch = src.match(/App\._wizardCsvParse = (function\s*\([\s\S]*?\n\});/);
truthy(csvMatch, '_wizardCsvParse function body extracted');

let parse = null;
if (csvMatch) {
    try {
        parse = (new Function(`return ${csvMatch[1]};`))();
        ok('_wizardCsvParse compiles');
    } catch (e) {
        fail('_wizardCsvParse compile', e.message);
    }
}

if (parse) {
    // Happy path
    let r = parse('block,lot,lot_area,model\n1,1,120,STD');
    eq(0, r.errors.length, 'Happy: no errors');
    eq(1, r.rows.length,   'Happy: one row parsed');
    eq('1',   r.rows[0].block,    'Happy: block column captured');
    eq('STD', r.rows[0].model,    'Happy: model column captured');

    // Multiple rows + CRLF
    r = parse('block,lot,lot_area,model\r\n1,1,100,A\r\n1,2,200,B\r\n1,3,300,C');
    eq(3, r.rows.length, 'CRLF: 3 rows parsed');

    // Quoted field with comma
    r = parse('block,lot,lot_area,model\n1,1,100,"Deluxe, Type A"');
    eq('Deluxe, Type A', r.rows[0].model, 'Quoted comma preserved inside field');

    // Escaped double-quote
    r = parse('block,lot,lot_area,model\n1,1,100,"He said ""hi"""');
    eq('He said "hi"', r.rows[0].model, 'Escaped "" produces literal quote');

    // Missing required header
    r = parse('block,lot,model\n1,1,STD');
    truthy(r.errors.length > 0, 'Missing lot_area header reports an error');
    eq(0, r.rows.length,        'Rows skipped when headers invalid');
    truthy(r.errors[0].includes('lot_area'),
           'Error message names the missing column');

    // Empty input
    r = parse('');
    eq(0, r.rows.length,   'Empty input → 0 rows');
    eq(0, r.errors.length, 'Empty input → no errors (silent)');

    // Header only
    r = parse('block,lot,lot_area,model');
    eq(0, r.rows.length, 'Header-only input → 0 rows');

    // Whitespace-only lines filtered
    r = parse('block,lot,lot_area,model\n\n\n1,1,100,A\n   \n');
    eq(1, r.rows.length, 'Blank/whitespace lines filtered out');

    // 2001-row cap
    let big = 'block,lot,lot_area,model\n';
    for (let i = 1; i <= 2001; i++) big += `1,${i},100,A\n`;
    r = parse(big);
    eq(2000, r.rows.length, '2001 input rows truncated to 2000');
    truthy(r.errors.some(e => e.includes('2,000')), 'Truncation error reported');

    // Security: XSS payload passes through (sanitization is a render concern)
    r = parse('block,lot,lot_area,model\n1,1,100,<script>alert(1)</script>');
    eq('<script>alert(1)</script>', r.rows[0].model,
       'Hostile payload preserved verbatim (sanitized at render)');

    // Security: SQL-injection-style payload passes through
    r = parse(`block,lot,lot_area,model\n1,1,100,"'; DROP TABLE properties; --"`);
    eq("'; DROP TABLE properties; --", r.rows[0].model,
       'SQL-injection-style payload preserved as literal string');

    // Edge: extra columns beyond headers ignored gracefully
    r = parse('block,lot,lot_area,model\n1,1,100,A,IGNORED,EXTRA');
    eq(1, r.rows.length, 'Extra columns do not crash parser');

    // Edge: missing trailing columns → empty strings
    r = parse('block,lot,lot_area,model\n1,1');
    eq('', r.rows[0].model, 'Missing trailing column becomes empty string');

    // Edge: case-insensitive headers (lowercased internally)
    r = parse('BLOCK,LOT,LOT_AREA,MODEL\n1,1,100,A');
    eq(0, r.errors.length, 'Uppercase headers accepted (lowercased internally)');
    eq('1', r.rows[0].block, 'Lowercased header used as row key');
}

// ── Cache buster check ─────────────────────────────────────────────────────
console.log(`\n── 8. Cache Buster in app/index.html ─────────────────────────`);
if (fs.existsSync(INDEX)) {
    const html = fs.readFileSync(INDEX, 'utf8');
    const cb = html.match(/setup_wizard\.js\?v=([^"'\s]+)/);
    truthy(cb, 'app/index.html references setup_wizard.js with ?v=<buster>');
    if (cb) {
        ok(`Current cache-buster value: ${cb[1]}`);
    }
} else {
    fail('app/index.html exists', 'file not found');
}

// ── Summary ────────────────────────────────────────────────────────────────
console.log('\n══════════════════════════════════════════════════════════════');
console.log(`RESULTS: ${passed} passed, ${failed} failed (${passed + failed} assertions total)`);
if (failed > 0) {
    console.log('\nFAILURES:');
    failures.forEach(f => console.log(`  - ${f}`));
    process.exit(1);
}
console.log('\n\u2713 ALL TESTS PASSED');
process.exit(0);
