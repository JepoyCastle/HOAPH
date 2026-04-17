# HOA PH (HOAPH)

Comprehensive Homeowners Association (HOA) management platform for Philippine communities, with a multi-tenant SaaS layer, operations modules, accounting workflows, homeowner services, and deployment-ready infrastructure.

## What This Repository Contains

This repository includes:

- A full HOA admin web app (PHP + MySQL + vanilla JS + Bootstrap)
- A SaaS-oriented layer for tenant-aware deployment
- Migration scripts for auth, billing, refunds, and feature rollbacks
- API handlers grouped by business modules
- Demo assets and operational scripts for deployment and verification
- Test scripts for core accounting, admin, and setup flows

## Core Capabilities

- Resident and property management
- Billing, dues, collections, and arrears tracking
- Payment posting, proof handling, and invoice operations
- Financial reports, journal entries, and fund transfers
- Violations, maintenance concerns, and construction permits
- Role-based action permissions with audit-aware workflows
- Tenant onboarding and multi-HOA SaaS administration

## Architecture Snapshot

- Backend: PHP 8.x, PDO-based MySQL access
- Frontend: Vanilla JavaScript single-page patterns + Bootstrap 5
- API routing: `php/api.php` and app equivalents with module delegation
- Security model: action-to-permission mapping via `action_permission_map`
- Source of truth: MySQL (Google Sheets sync support is incremental-only)

## Repository Structure

```text
app/                    Main application bundle (frontend + backend)
	js/                   App JS and modules
	php/                  API entry and business modules

php/                    SaaS/shared backend endpoints and resolver utilities
js/                     SaaS/admin web app scripts
saas/                   SaaS-specific app, migrations, and API handlers
migrations/             SQL migrations and rollback scripts
tests/                  PHP test scripts and schema fixtures
demo/                   Demo site assets
temp/                   Utility scripts for maintenance, validation, and ops

index.html              Root landing/entry page
INFRASTRUCTURE.md       Environment and deployment reference
```

## Key Modules (App Backend)

Representative modules under `app/php/modules/` include:

- `auth.php`, `users.php`, `tenants.php`, `tenant_management.php`
- `properties.php`, `owners.php`, `transfers.php`
- `invoices.php`, `payments.php`, `collection.php`, `arrears.php`
- `accounting/*` (chart of accounts, journal entries, reports, transfers)
- `construction_permits.php`, `maintenance.php`, `violations.php`
- `dashboard.php`, `reports.php`, `settings.php`, `audit_center.php`

## Local Development (XAMPP on Windows)

1. Clone or open this project in your XAMPP htdocs directory.
2. Start Apache and MySQL from XAMPP Control Panel.
3. Configure DB credentials in the relevant config files:
	 - `app/php/config.php`
	 - `php/config.php`
	 - `saas/php/api.php` (if required by your environment)
4. Run required SQL migrations from `migrations/` and `saas/migrations/`.
5. Open the app from your local URL, for example:
	 - `http://localhost/hoaph/`
	 - `http://localhost/hoaph/app/`

## Database and Migration Notes

- Every schema change should have a rollback counterpart.
- Existing migration sets include:
	- SaaS auth setup
	- Billing schema
	- Refunds schema
	- Password reset additions
	- Construction permit and settings additions

## Testing

Tests are available in `tests/` for major workflows such as:

- Accounting and financial behavior
- Property and payment handling
- Admin features and setup wizard paths
- SaaS auth flows

Run tests in a controlled environment with a dedicated test DB where possible.

## Deployment and Operations

Operational and infrastructure notes are documented in `INFRASTRUCTURE.md`.

Common operational scripts and diagnostics are located in `temp/` for:

- Data checks and schema verification
- Migration validation
- Environment patching and cleanup
- End-to-end and module-level smoke tests

## Security and Engineering Standards

- Follow `.github/instructions/HOA_SaaS.instructions.md`
- Follow `.github/instructions/php-coding-standards.instructions.md`
- Use prepared statements for all SQL operations
- Enforce permission checks via action-permission mapping
- Keep production and demo environments strictly separated

## Project Status

Active and evolving. This repository is used for ongoing development of HOA operations, accounting reliability, and SaaS multi-tenant enablement.

## Suggested Repository Description

Use this in GitHub repository settings for a clear public summary:

`Full-stack HOA management and multi-tenant SaaS platform (PHP/MySQL/JS) with billing, accounting, permits, homeowner services, and deployment-ready infrastructure.`
