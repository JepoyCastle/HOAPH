---
name: "refactor-app-js-module"
description: "Targeted dismantling of the legacy app/js/app.js monolith. Extracts exactly one domain at a time into an ES module under app/js/modules/, updates the App singleton to delegate, and verifies module-enabled gating."
argument-hint: "Domain to extract: e.g. 'invoices', 'concerns', 'gate-pass'"
---
# Refactor `app.js` Module

The `app/js/app.js` monolith is the largest piece of frontend technical debt (~25,000 lines). This skill extracts **one domain at a time** into an ES module and leaves `app.js` thinner.

> **Hard rule:** never partially extract a domain. If two domains share state, either extract both or stop and flag.

---

## Phase 1 — Identify the Slice

1. Confirm the **domain name** with the user (e.g. `invoices`).
2. In `app/js/app.js`, locate every:
   - State property: `App.invoicesState = {...}`, `App.invoicesCache`, etc.
   - Render function: `App.renderInvoicesPage`, `App.renderInvoicesTable`, `App.openInvoiceModal`, etc.
   - Helper / formatter scoped to invoices.
   - Router case: `case 'invoices':`.
   - Sidebar entry referencing `'invoices'`.
3. Detect coupling: search for invoice symbols referenced from **other** domains. Any cross-domain reference must be:
   - Pulled into the `App` public surface (kept on `App` after extraction), **or**
   - The extraction is aborted and reported as a debt flag.

State the inventory back to the user. Wait for approval.

---

## Phase 2 — Extract

1. Create `app/js/modules/{domain}.js` containing **only** that domain's code.
2. Preserve symbol names exactly (`App.renderInvoicesPage`, `App.invoicesState`, etc.) so external callers keep working.
3. Wrap the file:
   ```js
   (function (App) {
       'use strict';

       App.invoicesState = App.invoicesState || { filters: {}, page: 1, perPage: 25, cache: [] };

       App.renderInvoicesPage = function (container) {
           if (!App.isModuleEnabled('invoices')) {
               App.renderModuleDisabled(container);
               return;
           }
           // ...moved code...
       };

       // remaining moved functions
   })(window.App = window.App || {});
   ```
4. Replace any raw `fetch(` with `App.api(`.
5. Wrap user-supplied strings in `App.sanitizeHTML()` if missing.
6. Add a top-of-file comment: `// Extracted from app.js on YYYY-MM-DD. Do not re-merge.`

---

## Phase 3 — Slim `app.js`

1. Remove the moved code from `app/js/app.js`.
2. Leave the **router case** in place (it now delegates to the function defined in the new module — no behavioral change).
3. Leave the sidebar entry in place.
4. Verify `app.js` no longer defines any of the moved symbols (search the file).

---

## Phase 4 — Wire & Gate

1. Edit `app/index.php` (or whichever loads scripts): add `<script src="app/js/modules/{domain}.js"></script>` **after** `<script src="app/js/app.js"></script>`.
2. Confirm the entry point runs the `App.isModuleEnabled('{domain}')` gate.
3. If the module isn't already in the admin tools `MODULES` array, add it.

---

## Phase 5 — Smoke Test

Manually verify in the SPA:
- The domain renders for a tenant where the module is enabled.
- The domain shows the disabled state for a tenant where it's off.
- Create / read / update / delete still work end-to-end.
- Network tab shows `App.api()` calls with `X-CSRF-Token` set.
- No console errors referencing the domain.

---

## Output

- **Files created:** `app/js/modules/{domain}.js` (line count).
- **Files modified:** `app/js/app.js` (line count delta), `app/index.php`.
- **Symbols extracted:** list.
- **Coupling resolved / flagged:** list.
- **Estimated `app.js` reduction:** N lines.

If any cross-domain coupling forced a partial extraction, **stop**, revert, and append:
```
### ⚠️ Architectural Debt Flag
**Violation:** Domain '{domain}' is structurally coupled to '{other_domain}' via <symbols>.
**Recommended next prompt:** "/refactor-app-js-module {domain}+{other_domain} extracted together"
```
