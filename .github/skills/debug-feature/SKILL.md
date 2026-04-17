---
name: "debug-feature"
description: "Structured workflow for diagnosing and fixing bugs in existing modules. Walks through: reproduce, trace, diagnose, fix, patch PHPDoc, test. Use when a feature is broken or behaving unexpectedly."
argument-hint: "Describe the bug: e.g. 'Maintenance requests return empty list for staff users'"
---
# Debug Feature

A structured workflow for diagnosing and fixing bugs in existing La Belle HOA modules. Follow each step in order — no skipping.

## Phase 1: Reproduce

**Goal**: Understand exactly what is broken before touching any code.

### Steps

1. **Read the bug report** — Extract from the user's description:
   - What action triggers the bug?
   - What is the expected behavior?
   - What is the actual behavior?
   - Which user role / permissions are involved?

2. **Find the relevant code** — Search for:
   - The API action in `php/api.php` switch statement
   - The handler function in `php/modules/{module}.php` or legacy files
   - The JS function that calls the API in `js/modules/{module}.js`
   - Any related SQL in `php/upgrade.php`

3. **Read the handler** — Understand the full flow: input → validation → query → response.

4. **Check logs** — Look at `error_log` output, `logs/` directory, and browser console output mentioned by the user.

5. **Confirm reproduction path** — State back to the user: "The bug is: [X happens] when [Y action] because [Z suspected cause]. Correct?"

### Gate: Confirm the reproduction with the user before proceeding.

---

## Phase 2: Diagnose

**Goal**: Identify the root cause — not just the symptom.

### Steps

1. **Trace the data flow** — Follow the request from JS → API router → handler → SQL → response:
   - Is the correct action being called?
   - Are parameters being passed correctly?
   - Is the SQL query correct? Run it mentally with test data.
   - Is the permission check correct for the affected role?
   - Are there any type mismatches (string vs int, null vs empty)?

2. **Check common pitfalls**:
   - Permission not granted for the user's role
   - Missing `case` in api.php switch
   - Wrong column name in SQL
   - Missing `(int)` cast on ID parameter
   - `fetchAll()` vs `fetch()` mismatch
   - JSON decode failure (malformed input)
   - CSRF token mismatch
   - Consolidated lot logic (`consolidated_with_id`) not handled

3. **Identify root cause** — State the exact line(s) and reason.

---

## Phase 3: Fix

**Goal**: Apply the minimal, correct fix.

### Rules
- Fix only what is broken — do not refactor, restyle, or "improve" unrelated code
- If the fix involves financial calculations, use `bcmath` functions
- Set proper HTTP status codes on any new/modified error responses
- If the file lacks `declare(strict_types=1)`, add it (Boy Scout Rule)
- **Patch missing PHPDoc**: If any `handle_*` function in the file lacks PHPDoc, add it silently

### Steps

1. **Write the fix** — Make the smallest change that resolves the root cause
2. **Check for ripple effects** — Does this fix break anything else? Search for callers of the changed function.
3. **Present to user** — Show the diff and explain why this fixes the bug. Wait for approval.

### Gate: User must approve the fix before testing.

---

## Phase 4: Test

**Goal**: Verify the fix works and nothing else is broken.

### Steps

1. **Check for existing tests** — Look in `tests/test_{module}.php`
2. **If tests exist** — Run them and verify they pass. Add a new test case that specifically covers the bug scenario.
3. **If no tests exist** — Create a minimal test file covering:
   - The specific bug scenario (this should now pass)
   - The normal/happy path (regression check)
   - Edge cases related to the bug

4. **Run tests** — Execute and report results.
5. **Fix any failures** before marking done.

## Output

Summarize:
- **Root cause**: One sentence
- **Fix applied**: File(s) and line(s) changed
- **Tests**: Pass/fail count
- **PHPDoc patched**: List any functions where PHPDoc was added
