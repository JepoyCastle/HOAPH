---
description: "Generate a comprehensive test file for an existing PHP module, covering CRUD, validation, auth, edge cases, and business logic."
agent: "copilot"
tools: ["file_search", "read_file", "create_file", "semantic_search", "run_in_terminal"]
---
# Generate Tests

You are generating a test file for an existing module in the La Belle HOA system. The tests must be thorough — every endpoint, every field, every permission path.

## Input

The user will provide one of:
- **Module name**: e.g. `construction_permits` — you'll find and read `php/modules/{module}.php`
- **File path**: Direct path to the PHP module file

Read the module file first. Identify every `handle_*` function, every field it validates, every permission it checks, and every query it runs.

## Test File Structure

Create `tests/test_{module}.php` with this skeleton:

```php
<?php
declare(strict_types=1);
/**
 * Tests for {Module Name}
 * Covers: CRUD operations, input validation, authorization, edge cases, business logic
 * Uses: Direct function calls against a dedicated test database
 */
require_once __DIR__ . '/../php/database.php';
require_once __DIR__ . '/../php/modules/{module}.php';

// --- Test Database Setup ---
// Tests run against a dedicated test DB to avoid polluting production/demo data.
// The test DB is created from the same schema via upgrade.php.
$pdo = get_test_db_connection(); // Returns PDO connected to the test database

$passed = 0;
$failed = 0;
$errors = [];
$cleanup_ids = []; // Track IDs created during tests for tearDown

function test(string $name, bool $condition, int &$passed, int &$failed, array &$errors): void {
    if ($condition) {
        $passed++;
        echo "  PASS: $name\n";
    } else {
        $failed++;
        $errors[] = $name;
        echo "  FAIL: $name\n";
    }
}

// --- setUp: Insert seed data needed for tests ---
function setUp(PDO $pdo): array {
    // Insert minimal seed data (e.g. a test property, test user) that handlers depend on.
    // Return an associative array of IDs for use in tests.
    // Example:
    // $pdo->exec("INSERT INTO properties (block, lot, ...) VALUES ('TEST', '0', ...)");
    // return ['property_id' => (int)$pdo->lastInsertId()];
    return [];
}

// --- tearDown: Remove all test data ---
function tearDown(PDO $pdo, array $seed_ids, array $cleanup_ids): void {
    // Delete in reverse-dependency order to avoid FK violations.
    // Delete test-created records first, then seed data.
    foreach (array_reverse($cleanup_ids) as $table => $ids) {
        if (!empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("DELETE FROM $table WHERE id IN ($placeholders)");
            $stmt->execute($ids);
        }
    }
    // Delete seed data
    // Example: $pdo->prepare("DELETE FROM properties WHERE id = ?")->execute([$seed_ids['property_id']]);
}

$seed = setUp($pdo);

// --- Test calls are direct function invocations, not HTTP ---
// Example:
//   $result = handle_get_{module}($pdo, ['page' => 1], $test_user_id);
//   test('List returns success', $result['status'] === 'success', $passed, $failed, $errors);
```

## Direct Function Call Pattern

Tests call `handle_*()` functions directly — no HTTP, no curl, no `api_call()`:

```php
// Simulate a user with specific permissions
$test_user_id = 1; // seed user
$test_data = ['property_id' => $seed['property_id'], 'description' => 'Test item'];

// Create
$result = handle_save_{module}($pdo, $test_data, $test_user_id);
test('Create with valid data returns success', $result['status'] === 'success', $passed, $failed, $errors);
$created_id = $result['data']['id'] ?? 0;
$cleanup_ids['{module_table}'][] = $created_id;

// Read
$result = handle_get_{module}($pdo, ['id' => $created_id], $test_user_id);
test('Read by ID returns correct record', ($result['data']['id'] ?? 0) === $created_id, $passed, $failed, $errors);
```

## Required Test Sections

Generate tests for **all 5 categories**. Each section gets a clear header:

### Section 1: CRUD Operations
For every `handle_get_*`, `handle_save_*`, `handle_update_*`, `handle_delete_*`:
- Create with valid data → status is `success`
- Read single item by ID → returns correct record
- Read list → returns array, respects pagination/filters
- Update with valid changes → status is `success`, verify data changed
- Delete → status is `success`, verify record gone
- Read deleted item → fails or returns empty

### Section 2: Input Validation
For every field the handler validates:
- Missing required field → error with clear message
- Wrong data type (string for int, negative for unsigned) → error
- Empty string where value required → error
- Exceeding max length → error
- SQL injection payload: `' OR 1=1; DROP TABLE test; --` → error or safely handled
- XSS payload: `<script>alert('xss')</script>` → stored safely, not executed

### Section 3: Authorization
- No session/token → `Permission denied` or `401`
- User without `{module}` permission → rejected
- User without `{module}_edit` permission → cannot create/update
- User without `{module}_delete` permission → cannot delete
- User with correct permission → allowed
- Superadmin → bypasses all checks

### Section 4: Edge Cases
- Empty dataset (no rows) → returns empty array, not error
- Duplicate unique fields → proper error, not crash
- Non-existent ID for read/update/delete → `not found` error
- Zero and negative IDs → rejected
- Boundary pagination (page 0, page 99999) → handled gracefully
- Foreign key references to non-existent parent → error

### Section 5: Business Logic
- Read the module's handler functions and test any calculations, status transitions, date logic, or conditional rules
- Test each status enum transition if the module has a workflow
- Test computed fields (totals, balances, counts)
- Test filter combinations (multiple simultaneous filters)

## Output Format

End the test file with:
```php
echo "\n" . str_repeat('=', 50) . "\n";
echo "Results: $passed passed, $failed failed\n";
echo str_repeat('=', 50) . "\n";
if ($failed > 0) {
    echo "\nFailed tests:\n";
    foreach ($errors as $e) {
        echo "  - $e\n";
    }
    exit(1);
}
echo "\nAll tests passed.\n";
```

## Rules
- One test function call per assertion — never combine multiple checks into one `test()` call
- Use descriptive test names: `"Create permit with valid data returns success"`
- **Always** call `tearDown()` at the end — even if tests fail (wrap in try/finally)
- If the module has status transitions, test both valid and invalid transitions
- If the module references other tables (foreign keys), seed that data in `setUp()`
- **Direct calls only** — call `handle_*()` functions directly, never use HTTP/curl
- Tests must be runnable via `php tests/test_{module}.php` from the project root
