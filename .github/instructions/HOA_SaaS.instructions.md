# Project: La Belle HOA System (PHP/MySQL)

## Architecture
- **Stack**: PHP 8.3 + MySQL (PDO) backend, vanilla JS + Bootstrap 5 frontend, single-page app
- **Source of truth**: MySQL. Google Sheets is a synced read-replica only
- **API**: All requests route through `php/api.php` via `?action=` param — delegation only. Handlers live in `php/modules/`
- **Frontend**: `App` singleton in `js/app.js` — hash-based router. Module rendering in `js/modules/`
- **Permissions**: `action_permission_map` system — never hardcode role lists

## Workflow Standards
- Follow the `/implement-db-feature` skill for all new features: Schema → Backend → Security Gate → Frontend Logic → Frontend Wiring → Tests
- Every migration must include a rollback script in `migrations/`
- Every backend change triggers `@security-reviewer` audit before frontend work
- Tests use direct function calls against a dedicated test database with setUp/tearDown
- Use `bcmath` for all new financial calculations

## Key Rules
- **Firestore sync**: REMOVED — do not add back
- **Google Sheets sync**: Keep but bandwidth-wise — only changed/added rows
- **Delinquency rule**: `unpaid_months >= 4 AND outstanding_balance > 0.01` — canonical, identical everywhere
- **Consolidated lots**: Always check `consolidated_with_id` field

## Detailed Standards
See these companion instruction files for specifics:
- `php-coding-standards.instructions.md` — PSR-12, DB naming, security, error handling