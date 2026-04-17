---
description: "Use when writing or modifying any PHP code. Enforces PSR-12 coding style, database naming conventions, security practices, and error handling patterns."
applyTo: "php/**/*.php"
---
# PHP Coding Standards

## PSR-12 Style Rules

### Formatting
- Use **4 spaces** for indentation — never tabs
- Lines must not exceed **120 characters**; soft limit at 80
- Files must use `<?php` opening tag only — never short tags `<?`
- Files must end with a single blank line
- Add `declare(strict_types=1);` after the opening `<?php` tag in every new file
- **Boy Scout Rule**: When modifying an existing PHP file that lacks `declare(strict_types=1)`, add it. Leave the code cleaner than you found it

### Braces & Control Structures
- Opening brace on the **same line** as the declaration (K&R style):
  ```php
  function calculate_total($pdo, int $property_id): array {
      // body
  }

  if ($amount > 0) {
      // ...
  } elseif ($amount === 0) {
      // ...
  } else {
      // ...
  }
  ```
- Always use braces for control structures — never single-line `if` without braces
- Use `elseif` (one word), not `else if`
- Add one blank line between function/method definitions

### Naming
- **Functions**: `snake_case` — e.g. `get_property_details()`, `calculate_billing()`
- **Variables**: `$snake_case` — e.g. `$property_id`, `$total_amount`
- **Constants**: `UPPER_SNAKE_CASE` — e.g. `SESSION_LIFETIME`, `MAX_LOGIN_ATTEMPTS`
- **Booleans**: Prefix with `is_`, `has_`, `can_` — e.g. `$is_active`, `$has_balance`

### Type Declarations
- Add parameter types and return types on all new functions:
  ```php
  function get_owner_name(PDO $pdo, int $owner_id): ?string {
      // ...
  }
  ```
- Use nullable types (`?string`) rather than union with null when only one type is possible
- Use `void` return type when function returns nothing
- Use `never` return type for functions that always `exit` or `throw`

### PHPDoc
- Add PHPDoc blocks only when type signatures alone are insufficient (e.g. array shapes, complex return types):
  ```php
  /**
   * @param array{property_id: int, amount: float, period: string} $input_data
   * @return array{status: string, data?: array, message?: string}
   */
  ```
- Do not add PHPDoc that merely restates the type signature

## Database Naming Conventions

### Tables
- `snake_case`, **plural** — e.g. `properties`, `payments`, `maintenance_requests`
- Junction tables: `{table1}_{table2}` — e.g. `property_owners`

### Columns
- `snake_case` — e.g. `first_name`, `outstanding_balance`
- Primary key: always `id INT AUTO_INCREMENT PRIMARY KEY`
- Foreign keys: `{related_table_singular}_id` — e.g. `property_id`, `owner_id`
- Timestamps: `created_at DATETIME DEFAULT CURRENT_TIMESTAMP`, `updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Booleans: `TINYINT(1) DEFAULT 0` with `is_` prefix — e.g. `is_active`, `is_default`
- Status fields: `ENUM('value1','value2',...)` — e.g. `ENUM('pending','approved','rejected')`
- Money: `DECIMAL(12,2)` — never `FLOAT` or `DOUBLE`
- Money arithmetic: Use `bcmath` functions (`bcadd`, `bcsub`, `bcmul`, `bcdiv`, `bccomp`) with scale `2` for all new financial calculations. Do not rewrite legacy code using plain arithmetic — only apply `bcmath` in new features and when modifying existing financial logic

### Indexes
- Name pattern: `idx_{table_abbreviation}_{column}` — e.g. `idx_pay_prop`, `idx_mr_status`

### Table Options
- Always: `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`

## Security Practices

### SQL Injection Prevention
- **Always** use PDO prepared statements with `?` positional placeholders:
  ```php
  $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ? AND status = ?");
  $stmt->execute([$id, $status]);
  ```
- **Never** concatenate, interpolate, or sprintf user input into SQL:
  ```php
  // FORBIDDEN
  $pdo->query("SELECT * FROM properties WHERE id = $id");
  $pdo->query("SELECT * FROM properties WHERE id = " . $_GET['id']);
  $pdo->prepare("SELECT * FROM properties WHERE name = '$name'");
  ```
- For dynamic `IN (...)` clauses, build placeholder strings:
  ```php
  $placeholders = implode(',', array_fill(0, count($ids), '?'));
  $stmt = $pdo->prepare("SELECT * FROM properties WHERE id IN ($placeholders)");
  $stmt->execute($ids);
  ```
- For dynamic column ordering (`ORDER BY`), whitelist against allowed column names — never pass user input directly:
  ```php
  $allowed = ['name', 'created_at', 'amount'];
  $sort = in_array($input_data['sort'] ?? '', $allowed) ? $input_data['sort'] : 'created_at';
  $stmt = $pdo->prepare("SELECT * FROM payments ORDER BY $sort DESC");
  ```

### Input Validation
- **Type-cast** IDs immediately: `$id = (int)($input_data['property_id'] ?? 0);`
- **Trim** all string inputs: `$name = trim($input_data['name'] ?? '');`
- **Validate** before processing — fail fast with clear error messages:
  ```php
  if ($id <= 0) {
      echo json_encode(['status' => 'error', 'message' => 'Valid property ID is required']);
      exit;
  }
  ```
- **Validate emails**: `filter_var($email, FILTER_VALIDATE_EMAIL)`
- **Validate dates**: Check format matches `Y-m-d` or `Y-m-d H:i:s`
- **Validate enums**: Check against an explicit list of allowed values
- **Validate numbers**: `floatval()` for amounts, reject negative values where invalid

### XSS Prevention
- Use `htmlspecialchars($value, ENT_QUOTES, 'UTF-8')` when outputting user data in HTML contexts (emails, PDF templates)
- Store raw data in the database — escape at render time, not at storage time

### Authentication & Sessions
- Passwords: `password_hash($password, PASSWORD_DEFAULT)` and `password_verify()`
- CSRF: Verify `X-CSRF-TOKEN` header with `hash_equals()` on all non-GET requests
- Session: Call `session_regenerate_id(true)` after login to prevent session fixation
- Tokens: Generate with `bin2hex(random_bytes(32))` — never `rand()`, `mt_rand()`, or `uniqid()`

### File Uploads
- Randomize filenames: `bin2hex(random_bytes(4)) . '.' . $ext`
- Whitelist allowed extensions — never trust client-provided MIME types alone
- Store outside web root when possible; otherwise block direct execution via `.htaccess`

### Security Headers
- Every API entry point must set these headers (already centralized — do not remove):
  ```php
  header('X-Frame-Options: SAMEORIGIN');
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: no-referrer');
  header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
  ```

## Error Handling

### Structure
- Set PDO to exception mode (already in `database.php` — do not change):
  ```php
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
  ```
- Wrap handler logic in `try/catch` — catch specific exceptions:
  ```php
  try {
      // handler logic
  } catch (PDOException $e) {
      error_log("DB error in get_properties: " . $e->getMessage());
      echo json_encode(['status' => 'error', 'message' => 'Database error occurred']);
      exit;
  } catch (Exception $e) {
      error_log("Error in get_properties: " . $e->getMessage());
      echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
      exit;
  }
  ```

### Rules
- **Never** expose stack traces, SQL errors, or internal paths to the client
- **Always** `error_log()` the real error for server-side debugging
- **Always** return a sanitized, human-readable message to the client
- **Always** set the correct HTTP status code before error responses:
  - `400` — bad input (missing/invalid parameters)
  - `401` — not authenticated (no session, expired token)
  - `403` — permission denied (authenticated but unauthorized)
  - `404` — resource not found
  - `409` — conflict (duplicate entry, state violation)
  - `500` — unexpected server error
  ```php
  // Standard error response pattern
  http_response_code(403);
  echo json_encode(['status' => 'error', 'message' => 'Permission denied']);
  exit;
  ```
- For permission denials, throw `Exception('Permission denied.')` — the top-level catch will format the response with `403`
- Production must always have `ini_set('display_errors', 0)` — errors go to log only

### Audit Logging
- Log significant actions via `log_action($pdo, $user_id, $action_type, $description, $details)` for the `audit_log` table
- Include enough context in `$details` (JSON) to reconstruct what happened
