---
name: "implement-db-feature"
description: "Phased workflow for implementing database-backed features in the La Belle HOA system. Enforces strict order: schema migration first, then PHP backend handlers, then JS frontend, then tests. Each phase requires user approval before advancing."
argument-hint: "Describe the feature: e.g. 'Add car sticker tracking per property with expiry dates and QR codes'"
---
# Implement Database Feature

A strict phased workflow for building database-backed features. Each phase must be completed and reviewed before the next begins. Never skip ahead.

## Phase 1: Schema Design

**Goal**: Produce the complete database migration before writing any application code.

### Steps

1. **Gather requirements** — Read the user's feature description. If the data model is ambiguous, ask clarifying questions about:
   - What entities need to be stored (one table or multiple?)
   - Relationships to existing tables (`properties`, `owners`, `payments`, etc.)
   - Status workflows (does the entity have lifecycle states?)
   - Which fields are required vs optional
   - Money fields, date fields, enum fields

2. **Check existing schema** — Search `php/upgrade.php` and the codebase for related tables that already exist. Avoid creating duplicates.

3. **Draft the migration** — Write the `CREATE TABLE IF NOT EXISTS` block following these rules:
   - Table name: plural `snake_case` (e.g. `car_stickers`, `amenity_bookings`)
   - Primary key: `id INT AUTO_INCREMENT PRIMARY KEY`
   - Foreign keys: `{table_singular}_id INT NOT NULL` with comment noting the reference
   - Timestamps: `created_at DATETIME DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
   - Money: `DECIMAL(12,2)` — never FLOAT
   - Booleans: `TINYINT(1) DEFAULT 0` with `is_` prefix
   - Status: `ENUM('value1','value2',...)` with DEFAULT
   - Indexes: `idx_{abbrev}_{column}` on foreign keys, status, and frequently filtered columns
   - Engine: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
   - Guard with `SHOW TABLES LIKE` or `columnExists()` for idempotency

4. **If altering an existing table** — Use `ALTER TABLE` guarded by `columnExists()`:
   ```php
   if (!columnExists($pdo, 'table_name', 'new_column')) {
       $pdo->exec("ALTER TABLE table_name ADD COLUMN new_column ...");
   }
   ```

5. **Draft the rollback script** — Create `migrations/rollback_{module}.sql` that undoes the migration:
   ```sql
   -- Rollback: {module}
   -- Run this to undo the migration if needed
   DROP TABLE IF EXISTS {table_name};
   -- Or for ALTER TABLE changes:
   -- ALTER TABLE {table} DROP COLUMN {column};
   ```
   Every migration MUST have an accompanying rollback — no exceptions.

6. **Present to user** — Show the full migration SQL, rollback script, and explain each design decision. Wait for approval.

### Gate: Do NOT proceed to Phase 2 until the user approves the schema.

---

## Phase 2: Backend Logic

**Goal**: Implement all PHP handler functions and wire them into the API router.

### Steps

1. **Create the module file** at `php/modules/{module}.php`:
   - Start with `declare(strict_types=1);`
   - Implement `handle_get_{module}()` — list with optional filters, pagination via `LIMIT ? OFFSET ?`
   - Implement `handle_get_{module}_detail()` — single record by ID (if needed)
   - Implement `handle_save_{module}()` — create new record (INSERT)
   - Implement `handle_update_{module}()` — update existing record (UPDATE with WHERE id = ?)
   - Implement `handle_delete_{module}()` — soft delete or hard delete as appropriate
   - Implement any status transition handlers if the entity has a workflow

2. **Every handler must**:
   - Accept `(PDO $pdo, array $data, int $user_id)` and return `array`
   - Validate permissions as the first action (`if (!$granted) throw new Exception('Permission denied.')`)
   - Validate all input: type-cast IDs with `(int)`, trim strings, validate enums against allowed list, validate dates
   - Use PDO prepared statements with `?` placeholders — no concatenation
   - Use `bcmath` functions (`bcadd`, `bcsub`, `bcmul`, `bcdiv` with scale 2) for all money arithmetic
   - Wrap logic in try/catch, `error_log()` real errors, return `['status' => 'error', 'message' => '...']` to client
   - Set proper HTTP status codes: `400` bad input, `401` not authenticated, `403` permission denied, `404` not found, `409` conflict
   - Return `['status' => 'success', 'data' => ...]` on success
   - **Autofill PHPDoc**: Add PHPDoc blocks with `@param` and `@return` array shapes on all `handle_*` functions. If modifying an existing file with missing PHPDoc, patch it in silently

3. **Wire into `php/api.php`**:
   - Add `require_once __DIR__ . '/modules/{module}.php';` at the top
   - Add `case` entries in the `switch($action)` — delegation only, no inline logic:
     ```php
     case 'get_{module}':
         $response = handle_get_{module}($pdo, $input_data, $user_id);
         break;
     ```
   - Add all actions to `$action_permission_map`:
     ```php
     'get_{module}' => ['{module}'],
     'save_{module}' => ['{module}_edit'],
     'update_{module}' => ['{module}_edit'],
     'delete_{module}' => ['{module}_delete'],
     ```

4. **Present to user** — Show all handler functions and API wiring. Wait for approval.

### Gate: Do NOT proceed to the Security Audit Gate until the user approves the backend.

---

## Security Audit Gate

**Goal**: Every backend implementation must pass a security review before frontend work begins.

After Phase 2 is approved, invoke `@security-reviewer` as a subagent to audit the new module file (`php/modules/{module}.php`). The review must check:
- SQL injection prevention (prepared statements)
- Input validation completeness
- Permission checks on every handler
- Financial integrity (if money is involved)
- XSS prevention in any HTML output

If the security reviewer finds **CRITICAL** or **HIGH** severity issues, fix them before proceeding. **MEDIUM** and **LOW** findings can be noted and addressed later.

### Gate: Do NOT proceed to Phase 3a until all CRITICAL/HIGH security findings are resolved.

---

## Phase 3a: Frontend Logic

**Goal**: Build the JS module with state management, rendering, and form logic — no API wiring yet.

### Steps

1. **Create JS module** at `js/modules/{module}.js`:
   - Add `App.{camelCase}State` object for filters, pagination, current page, local data cache
   - Add `App.render{PascalCase}Page(container)` — main page with filter bar + data table or card grid
   - Add modal forms for create/edit with proper field types and client-side validation
   - Use `App.sanitizeHTML()` on every user-provided value displayed in the UI
   - Show loading states, empty states, and inline validation feedback
   - **Do NOT wire API calls yet** — use placeholder data or empty arrays

2. **Present to user** — Show the JS module with rendering logic. Wait for approval.

### Gate: Do NOT proceed to Phase 3b until the user approves the frontend logic.

---

## Phase 3b: Frontend Wiring

**Goal**: Connect the JS module to backend APIs, wire routing/sidebar/permissions.

### Steps

1. **Wire API calls** in the JS module:
   - Replace placeholder data with `App.api(action, payload, method)` calls — never raw `fetch`
   - Add success toasts, error modals, and loading spinners
   - Handle permission-based UI (hide edit/delete buttons if user lacks `{module}_edit`/`{module}_delete`)

2. **Wire into `index.html`**:
   - Add `<script src="js/modules/{module}.js"></script>` after the `app.js` script tag

3. **Wire into router** in `js/app.js`:
   - Add `case '{module}':` to the hash router

4. **Wire into sidebar** in `js/app.js`:
   - Add entry to the appropriate `navGroups` section

5. **Set up permissions**:
   - Add `{module}`, `{module}_edit`, `{module}_delete` to role templates in `getRoleTemplate()`
   - Add to `MODULES` array in `js/admin_tools.js` if the module should be toggleable

6. **Present to user** — Show all wiring changes. Wait for approval.

### Gate: Do NOT proceed to Phase 4 until the user approves the frontend wiring.

---

## Phase 4: Tests

**Goal**: Generate a comprehensive test file before the feature is considered done.

### Steps

1. **Create test file** at `tests/test_{module}.php` using direct function calls (not HTTP)
2. **Use setUp/tearDown** — seed test data in `setUp()`, clean up in `tearDown()` with a dedicated test database
3. **Cover all 5 required categories**:

   | Category | What to test |
   |----------|-------------|
   | **CRUD** | Create, read single, read list, update, delete — each with valid data |
   | **Validation** | Missing required fields, wrong types, empty strings, SQL injection (`'; DROP TABLE --`), XSS (`<script>alert(1)</script>`) |
   | **Authorization** | No session, wrong permission, correct permission, superadmin bypass |
   | **Edge cases** | Empty dataset, non-existent ID, duplicate unique fields, zero/negative IDs, boundary pagination |
   | **Business logic** | Status transitions (valid + invalid), calculations, date boundaries, filter combinations |

3. **Run the tests** — Execute `php tests/test_{module}.php` and report results
4. **Fix any failures** before marking done

### Gate: Feature is NOT done until all tests pass.

---

## Completion Checklist

After all 4 phases, verify every deliverable exists:

- [ ] Migration added to `php/upgrade.php`
- [ ] Rollback script at `migrations/rollback_{module}.sql`
- [ ] PHP module at `php/modules/{module}.php` with PHPDoc on all handlers
- [ ] Security audit passed (no CRITICAL/HIGH findings)
- [ ] Actions wired in `php/api.php` switch + permission map
- [ ] JS module at `js/modules/{module}.js`
- [ ] Script tag in `index.html`
- [ ] Router case in `js/app.js`
- [ ] Sidebar entry in `js/app.js`
- [ ] Permission keys in `getRoleTemplate()` role templates
- [ ] MODULES entry in `js/admin_tools.js` (if toggleable)
- [ ] Test file at `tests/test_{module}.php`
- [ ] All tests passing

## Decision Points

| Situation | Action |
|-----------|--------|
| Feature only needs a new column, not a new table | Skip table creation, do ALTER TABLE in Phase 1. Rollback = `ALTER TABLE DROP COLUMN` |
| Feature is read-only (no create/edit/delete) | Skip save/update/delete handlers in Phase 2, skip modal forms in Phase 3a |
| Feature is backend-only (API for portal/guard) | Skip Phase 3a/3b entirely, still do Security Gate + Phase 4 |
| Feature extends an existing module | Read the existing module first, add handlers to the existing file instead of creating a new one |
| Status workflow exists | Add `handle_update_{module}_status()` with transition validation in Phase 2 |
| Feature involves money | Use `bcmath` functions with scale 2 — flag in Security Gate if plain arithmetic used |
