---
description: "Use when writing or modifying any frontend JS. Enforces App singleton patterns, ES module structure, CSRF-aware API calls, and the app.js dismantling strategy."
applyTo: "{js/**/*.js,app/js/**/*.js}"
---
# JavaScript / Frontend Standards

## 1. Architecture

- Single-page app. Hash router lives in `app/js/app.js` (the `App` singleton).
- **All new domain logic ships as ES modules under `app/js/modules/{module}.js`.** Do not grow the legacy `app.js` monolith.
- Each module exposes:
  - `App.{moduleCamelCase}State = { filters, page, perPage, cache }`
  - `App.render{Module}Page(container)`
  - Modal / form functions scoped under `App.{moduleCamelCase}.*`

## 2. API Calls

- **Always** `App.api(action, payload, method)`. Never raw `fetch()` or `XMLHttpRequest`.
- `App.api` automatically:
  - Sends `X-CSRF-Token`.
  - Handles `401` (logout + reload) and `403` (toast).
  - JSON-encodes the body and parses the response.
- If you find a `fetch(` in a module file, replace it with `App.api(`.

## 3. Module Activation

- Before rendering or wiring events, gate on:
  ```js
  if (!App.isModuleEnabled('violations')) {
      App.renderModuleDisabled(container);
      return;
  }
  ```
- Tenants disable modules via the admin tools UI; rendering anything for a disabled module is a bug.

## 4. Rendering

- Use `App.sanitizeHTML(value)` on **every** user-supplied string before injecting it into DOM/HTML strings.
- Bootstrap 5 utility classes + design tokens from `tokens.css`. No inline styles for colors, spacing, or typography.
- Pagination, search, and filters are **server-side**. Don't fetch all rows and filter on the client.
- Debounce search inputs (≥ 300ms).

## 5. Forms

- Build modals via `App.openModal({ title, body, footer })`.
- Disable the submit button while `App.api()` is in flight; show a spinner.
- Show server-side error messages inline via `App.fieldError(form, field, message)`.

## 6. ES Module Refactoring (`app.js` Dismantling)

When asked to extract a slice of `app.js`:

1. Pick exactly one domain (e.g., invoices, concerns, gate-pass).
2. Move handlers + state + rendering to `app/js/modules/{domain}.js`.
3. In `app.js`, replace the moved code with a router delegate:
   ```js
   case 'violations':
       App.renderViolationsPage(container);
       break;
   ```
4. Add a `<script src="app/js/modules/{domain}.js"></script>` tag *after* `app/js/app.js` in `app/index.php`.
5. Verify `App.isModuleEnabled('{domain}')` is checked at the entry point.
6. Run a smoke pass on the moved domain.

**Never partially move** a domain — if invoices share state with payments, move both or stop and flag.

## 7. Boy Scout Targets

- Replace `fetch(` with `App.api(`.
- Replace `innerHTML = userValue` with `App.sanitizeHTML(userValue)`.
- Add `App.isModuleEnabled` gate where missing.
- Replace `Math.random()` for IDs with `crypto.getRandomValues`.

## 8. Forbidden

- ❌ New code added to `app/js/app.js` (only routing/delegation lives there going forward).
- ❌ Raw `fetch` or `XMLHttpRequest`.
- ❌ jQuery (we don't ship it).
- ❌ String-concatenated HTML containing un-sanitized user values.
- ❌ Client-side currency math. Trust the server.
