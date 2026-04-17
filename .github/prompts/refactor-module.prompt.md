---
description: "Refactor or create a PHP+JS module following project conventions, with tests and documentation included."
agent: "copilot"
tools: ["file_search", "read_file", "create_file", "replace_string_in_file", "run_in_terminal", "semantic_search"]
---
# Refactor / Create Module

You are refactoring or building a module for the La Belle HOA system. Every module delivery **must** include backend, frontend, tests, and wiring — nothing is optional.

## Input

The user will provide:
- **Module name**: e.g. `violations`, `car_stickers`, `amenity_booking`
- **Description**: What the module does
- **Fields/columns**: Data model (optional — infer from description if not given)

## Step-by-step Workflow

### 1. Database Migration (`php/upgrade.php`)
- Add `CREATE TABLE IF NOT EXISTS` with all columns
- Follow naming conventions: plural snake_case table, `id` PK, `{table}_id` FKs, `created_at`/`updated_at` timestamps
- Money columns: `DECIMAL(12,2)`. Booleans: `TINYINT(1) DEFAULT 0` with `is_` prefix
- Add indexes: `idx_{abbrev}_{column}`
- Use `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
- Guard with `columnExists()` / `SHOW TABLES LIKE` for idempotency

### 1b. Rollback Script (`migrations/rollback_{module}.sql`)
Every migration **must** have a rollback. Create a SQL file that undoes the migration:
```sql
-- Rollback: {module}
DROP TABLE IF EXISTS {table_name};
```

### 2. PHP Module (`php/modules/{module}.php`)
- Add `declare(strict_types=1);`
- Create `handle_*` functions: `handle_get_{module}`, `handle_save_{module}`, `handle_update_{module}`, `handle_delete_{module}`
- Each handler receives `($pdo, $data, $user_id)` and returns `['status' => 'success', 'data' => ...]`
- Include input validation (type-cast IDs, trim strings, validate enums/dates)
- Use PDO prepared statements with `?` placeholders — never concatenate input into SQL
- Use `bcmath` (`bcadd`, `bcsub`, `bcmul`, `bcdiv`) for any money calculations
- Set proper HTTP status codes: `400` bad input, `403` permission denied, `404` not found, `409` conflict
- Wrap in try/catch, `error_log()` real errors, return sanitized messages
- **Autofill PHPDoc**: Add PHPDoc blocks with `@param` and `@return` array shapes on all `handle_*` functions

### 3. API Wiring (`php/api.php`)
- Add `require_once __DIR__ . '/modules/{module}.php';` at top
- Add `case` entries in the `switch($action)` block — delegation only, no inline logic
- Add actions to `$action_permission_map` with permission keys: `{module}`, `{module}_edit`, `{module}_delete`

### 4. JS Module (`js/modules/{module}.js`)
- Add `App.{module}State` object for filters/pagination
- Add `App.render{Module}Page(container)` — table/card view with filters
- Add modal forms for create/edit using `App.api()` for all backend calls
- Use `App.sanitizeHTML()` on all user-facing text
- Register in sidebar via `navGroups` in `app.js`

### 5. HTML Wiring (`index.html`)
- Add `<script src="js/modules/{module}.js"></script>` after `app.js`

### 6. Router (`js/app.js`)
- Add `case '{module}':` to hash router

### 7. Permissions
- Add to `getRoleTemplate()` role templates: `{module}`, `{module}_edit`, `{module}_delete`
- Add to `MODULES` array in `js/admin_tools.js` if module should be toggleable

### 8. Tests (`tests/test_{module}.php`)
Generate a test file covering **all 5 categories**:
- **CRUD**: Create with valid data, read single + list, update, delete
- **Input validation**: Missing fields, invalid types, empty strings, SQL injection payloads, XSS payloads
- **Authorization**: No session → rejected, wrong permission → rejected, correct permission → allowed, superadmin → allowed
- **Edge cases**: Empty dataset, duplicates, boundary values, foreign key integrity
- **Business logic**: Module-specific calculations and rules

Use the test template:
```php
<?php
require_once __DIR__ . '/../php/database.php';
$pdo = get_db_connection();
$passed = 0; $failed = 0; $errors = [];

function test($name, $condition, &$passed, &$failed, &$errors) {
    if ($condition) { $passed++; echo "  PASS: $name\n"; }
    else { $failed++; $errors[] = $name; echo "  FAIL: $name\n"; }
}

// ... test sections ...

echo "\n=== Results: $passed passed, $failed failed ===\n";
if ($failed > 0) { echo "Failures:\n"; foreach ($errors as $e) echo "  - $e\n"; exit(1); }
```

## Output Checklist

Before finishing, confirm all deliverables:
- [ ] Migration in `php/upgrade.php`
- [ ] Rollback script at `migrations/rollback_{module}.sql`
- [ ] PHP module at `php/modules/{module}.php`
- [ ] Cases + permission map entries in `php/api.php`
- [ ] JS module at `js/modules/{module}.js`
- [ ] Script tag in `index.html`
- [ ] Router case in `js/app.js`
- [ ] Permission keys in role templates
- [ ] Test file at `tests/test_{module}.php`
