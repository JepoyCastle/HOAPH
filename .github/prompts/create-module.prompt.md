---
description: "Create a backend-only PHP module: migration, handler functions, API wiring, permissions, and tests. No JS frontend."
agent: "copilot"
tools: ["file_search", "read_file", "create_file", "replace_string_in_file", "run_in_terminal", "semantic_search"]
---
# Create Module (Backend Only)

You are creating a backend-only module for the La Belle HOA system. This delivers: migration + rollback, PHP handlers, API wiring, permissions, and tests. No JS/frontend work.

Use `/refactor-module` instead if you also need frontend (JS module, routing, sidebar).

## Input

The user will provide:
- **Module name**: e.g. `violations`, `car_stickers`
- **Description**: What the module does
- **Fields/columns**: Data model (optional — infer from description if not given)

## Step-by-step Workflow

### 1. Database Migration (`php/upgrade.php`)
- Add `CREATE TABLE IF NOT EXISTS` with all columns
- Follow naming conventions: plural snake_case table, `id` PK, `{table}_id` FKs, `created_at`/`updated_at` timestamps
- Money columns: `DECIMAL(12,2)`, use `bcmath` for arithmetic. Booleans: `TINYINT(1) DEFAULT 0` with `is_` prefix
- Add indexes: `idx_{abbrev}_{column}`
- Use `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`
- Guard with `columnExists()` / `SHOW TABLES LIKE` for idempotency

### 2. Rollback Script (`migrations/rollback_{module}.sql`)
Every migration **must** have a rollback. Create a SQL file that undoes the migration:
```sql
-- Rollback: {module}
-- Run this to undo the migration if needed
DROP TABLE IF EXISTS {table_name};
-- Or for ALTER TABLE changes:
-- ALTER TABLE {table} DROP COLUMN {column};
```

### 3. PHP Module (`php/modules/{module}.php`)
- Add `declare(strict_types=1);`
- Create `handle_*` functions: `handle_get_{module}`, `handle_save_{module}`, `handle_update_{module}`, `handle_delete_{module}`
- Each handler receives `(PDO $pdo, array $data, int $user_id)` and returns `['status' => 'success', 'data' => ...]`
- Validate permissions first, then validate input (type-cast IDs, trim strings, validate enums/dates)
- Use PDO prepared statements with `?` placeholders — never concatenate input
- Use `bcmath` (`bcadd`, `bcsub`, `bcmul`, `bcdiv`) for any money calculations
- Set proper HTTP status codes: `400` bad input, `403` permission denied, `404` not found, `409` conflict
- Wrap in try/catch, `error_log()` real errors, return sanitized messages
- **Autofill PHPDoc**: Add PHPDoc blocks for all `handle_*` functions with `@param` and `@return` array shapes

### 4. API Wiring (`php/api.php`)
- Add `require_once __DIR__ . '/modules/{module}.php';` at top
- Add `case` entries in the `switch($action)` block — delegation only, no inline logic
- Add actions to `$action_permission_map` with permission keys: `{module}`, `{module}_edit`, `{module}_delete`

### 5. Permissions
- Add to `getRoleTemplate()` role templates: `{module}`, `{module}_edit`, `{module}_delete`
- Add to `MODULES` array in `js/admin_tools.js` if module should be toggleable

### 6. Tests (`tests/test_{module}.php`)
Generate tests using **direct function calls** (not HTTP):
- Require the module file directly and call `handle_*()` functions
- Use setUp/tearDown with a dedicated test database
- Cover all 5 categories: CRUD, input validation, authorization, edge cases, business logic

## Output Checklist

Before finishing, confirm all deliverables:
- [ ] Migration in `php/upgrade.php`
- [ ] Rollback script at `migrations/rollback_{module}.sql`
- [ ] PHP module at `php/modules/{module}.php` with PHPDoc on all handlers
- [ ] Cases + permission map entries in `php/api.php`
- [ ] Permission keys in role templates
- [ ] Test file at `tests/test_{module}.php`
- [ ] All tests passing
