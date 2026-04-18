# La Belle HOA System — Architecture v2.0

**Principal Architect Document**
**Date**: April 18, 2026
**Status**: DRAFT — Working Master Document

---

## Table of Contents

1. [Executive Summary](#1-executive-summary)
2. [Current State Analysis](#2-current-state-analysis)
3. [Architectural Redesign Plan](#3-architectural-redesign-plan)
4. [Frontend Overhaul Strategy](#4-frontend-overhaul-strategy)
5. [Future Feature Pipeline](#5-future-feature-pipeline)
6. [Migration & Rollout Strategy](#6-migration--rollout-strategy)
7. [Progress Tracker](#7-progress-tracker)

---

## 1. Executive Summary

This document defines the technical strategy for evolving the La Belle HOA Management System from its current monolithic PHP/MySQL architecture into a scalable, mobile-first, multi-tenant SaaS platform compliant with DHSUD (Department of Human Settlements and Urban Development) regulations for Philippine subdivisions.

### Key Objectives

| Objective | Current State | Target State |
|-----------|---------------|--------------|
| PHP structure | Flat procedural modules (~49 files) | Layered service architecture with dependency injection |
| MySQL schema | Implicit schema + ad-hoc migrations | Versioned, indexed, partitioned for scale |
| GAS integration | Removed (per user directive) | N/A — replaced by native export/sync |
| Frontend | 25K+ line monolith `app.js` | Module-split SPA with lazy loading |
| Mobile experience | Bootstrap 5 responsive (basic) | Mobile-first PWA with offline capability |
| Theme system | Basic dark/light toggle | CSS custom properties with hardware-accelerated transitions |
| Validation | Server-side only | Dual-layer: aggressive UI-level + server-side |

---

## 2. Current State Analysis

### 2.1 System Topology

```
                    ┌─────────────────────────┐
                    │     hoaph.site           │
                    │  Marketing + SaaS Auth   │
                    │  index.html + saas_app.js│
                    └────────┬────────────────┘
                             │
              ┌──────────────┼──────────────┐
              ▼              ▼              ▼
   ┌──────────────┐  ┌────────────┐  ┌─────────────┐
   │  SaaS API    │  │  Admin API │  │  Tenant API │
   │ saas/php/    │  │ admin/php/ │  │  app/php/   │
   │ php/modules/ │  │            │  │  49 modules │
   └──────┬───────┘  └─────┬──────┘  └──────┬──────┘
          │                │                │
          ▼                ▼                ▼
   ┌─────────────┐  ┌─────────────┐  ┌────────────────┐
   │hoaph_saas_db│  │hoaph_saas_db│  │hoaph_{slug}_db │
   │  10 tables  │  │  (shared)   │  │  30+ tables    │
   └─────────────┘  └─────────────┘  └────────────────┘
```

### 2.2 Strengths

- **Security posture**: Excellent. PDO with `EMULATE_PREPARES=false`, CSRF with `hash_equals()`, session hardening, rate limiting, constant-time password comparison, security headers.
- **Multi-tenancy**: Clean database-per-tenant isolation with subdomain routing and config-outside-webroot pattern.
- **Permission system**: Flexible `action_permission_map` with per-user `custom_permissions` overrides — not hardcoded role lists.
- **Financial calculations**: `bcmath` for precision, FIFO arrears processing, proper audit logging.
- **SaaS billing**: Full PayMongo integration with webhook-driven lifecycle, tiered pricing, trial management.

### 2.3 Technical Debt

| Area | Debt | Severity | Impact |
|------|------|----------|--------|
| **app.js monolith** | ~25,000+ lines in single file | CRITICAL | Unmaintainable, no code splitting, full parse on every page load |
| **No build pipeline** | Vanilla JS with `<script>` tags | HIGH | No tree-shaking, no minification, no source maps in production |
| **Procedural PHP** | Flat function-based modules, no autoloading | MEDIUM | Works but limits testability and reuse |
| **Schema versioning** | Mix of numbered (`001_`) and named migrations | MEDIUM | No migration runner, manual execution, no state tracking |
| **No test coverage** | `tests/` directory exists but sparse | HIGH | Regressions caught manually |
| **CSS fragmentation** | Inline styles in SaaS, separate `style.css` for tenant, no shared design tokens | MEDIUM | Theme inconsistency across layers |
| **No offline support** | Fully server-dependent | LOW | Standard for admin tools, but limits field use |

### 2.4 Google Apps Script Status

**GAS integration has been fully removed** from the production codebase per explicit user directive. The system's source of truth is MySQL. Google Sheets was previously used as a synced read-replica and has been deprecated. The only remaining Google reference is Gmail SMTP (App Passwords) for email delivery, which is a standard transactional email integration, not a GAS dependency.

**No GAS resilience strategy is needed** — the integration no longer exists.

---

## 3. Architectural Redesign Plan

### 3.1 PHP Modernization — Layered Service Architecture

#### Current: Flat Module Pattern
```
api.php → get_module_routes() → require_once "modules/{module}.php"
         → handle_{action}($pdo, $data, $user_id, $role, $granted)
```

#### Target: Service Layer Pattern (Incremental Migration)

The goal is NOT a framework migration (no Laravel/Symfony). The goal is to introduce structure within the existing vanilla PHP stack while maintaining backward compatibility with the current `?action=` routing.

```
api.php (unchanged — entry point)
  │
  ├── middleware/         # Extracted from inline code in api.php
  │   ├── CsrfMiddleware.php
  │   ├── AuthMiddleware.php
  │   └── PermissionMiddleware.php
  │
  ├── services/           # Business logic extracted from handlers
  │   ├── BillingService.php
  │   ├── PropertyService.php
  │   ├── ArrearsService.php
  │   ├── ReportService.php
  │   └── NotificationService.php
  │
  ├── repositories/       # Data access layer (wraps PDO queries)
  │   ├── PropertyRepository.php
  │   ├── PaymentRepository.php
  │   └── ArrearsRepository.php
  │
  └── modules/            # Existing handlers (thin — delegate to services)
      ├── properties.php  # handle_get_properties() calls PropertyService
      └── ...
```

#### Migration Strategy (Non-Breaking)

**Phase 1 — Extract Middleware** (Week 1-2)
- Pull CSRF, auth, and permission checks out of each `api.php` into reusable middleware files
- `api.php` calls middleware in sequence before dispatching to handler
- No handler changes required

**Phase 2 — Introduce Autoloader** (Week 2-3)
- Add PSR-4 autoloader via `spl_autoload_register()` — no Composer required initially
- Namespace: `App\Services\`, `App\Repositories\`, `App\Middleware\`
- Add `declare(strict_types=1)` to all new files per coding standards

**Phase 3 — Service Extraction** (Ongoing, feature-by-feature)
- When touching a module for a new feature, extract its business logic into a Service class
- The handler becomes a thin adapter: parse input → call service → format response
- Services are unit-testable without HTTP context

```php
// BEFORE (in modules/properties.php)
function handle_get_properties(PDO $pdo, array $data, int $user_id, string $role, array $granted): array {
    // 200 lines of mixed SQL + business logic + formatting
}

// AFTER (handler stays, delegates)
function handle_get_properties(PDO $pdo, array $data, int $user_id, string $role, array $granted): array {
    $service = new \App\Services\PropertyService(new \App\Repositories\PropertyRepository($pdo));
    return $service->list($data, $user_id, $role, $granted);
}
```

**Phase 4 — Introduce Composer** (When convenient)
- Add `composer.json` for autoloading and dependency management
- Move PHPMailer, TCPDF from bundled copies to Composer packages
- Add PHPUnit for automated testing

### 3.2 MySQL Schema Optimization

#### 3.2.1 Migration Framework

**Problem**: Migrations are manually executed SQL files with no state tracking.

**Solution**: Lightweight PHP migration runner.

```sql
-- Track applied migrations per database
CREATE TABLE schema_migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    migration VARCHAR(255) NOT NULL UNIQUE,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    checksum CHAR(64) NOT NULL COMMENT 'SHA-256 of migration file'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

```php
// migrations/runner.php — execute from CLI
// php migrations/runner.php up [--tenant=slug|--saas|--all]
// php migrations/runner.php down <migration_name>
// php migrations/runner.php status
```

**Naming convention going forward**: `{NNN}_{YYYY-MM-DD}_{description}.sql`

#### 3.2.2 Index Optimization

Priority indexes for tenant databases (based on observed query patterns):

```sql
-- Properties (most queried table)
CREATE INDEX idx_prop_status ON properties (status);
CREATE INDEX idx_prop_consolidated ON properties (consolidated_with_id);
CREATE INDEX idx_prop_lot ON properties (block_number, lot_number);

-- Payments (frequent date-range + property lookups)
CREATE INDEX idx_pay_date_prop ON payments (payment_date, property_id);
CREATE INDEX idx_pay_status ON payments (status);
CREATE INDEX idx_pay_period ON payments (billing_period);

-- Arrears (FIFO processing, delinquency checks)
CREATE INDEX idx_arr_prop_status ON arrears (property_id, status);
CREATE INDEX idx_arr_period ON arrears (billing_period);
CREATE INDEX idx_arr_source ON arrears (source_arrear_id);

-- Audit log (admin queries by date + user)
CREATE INDEX idx_audit_date ON audit_log (created_at);
CREATE INDEX idx_audit_user ON audit_log (user_id, action_type);

-- Maintenance requests (dashboard + status filtering)
CREATE INDEX idx_maint_status ON maintenance_requests (status, priority);
CREATE INDEX idx_maint_prop ON maintenance_requests (property_id);
CREATE INDEX idx_maint_assigned ON maintenance_requests (assigned_to);

-- Bookings (calendar queries)
CREATE INDEX idx_book_dates ON bookings (start_date, end_date);
CREATE INDEX idx_book_facility ON bookings (facility_id, status);
```

#### 3.2.3 Partitioning Strategy (Scale-Ready)

For tenants exceeding 1,000 properties (Enterprise plan):

```sql
-- Partition payments by year for fast date-range queries
ALTER TABLE payments PARTITION BY RANGE (YEAR(payment_date)) (
    PARTITION p2024 VALUES LESS THAN (2025),
    PARTITION p2025 VALUES LESS THAN (2026),
    PARTITION p2026 VALUES LESS THAN (2027),
    PARTITION p_future VALUES LESS THAN MAXVALUE
);

-- Partition audit_log by quarter (grows fastest)
ALTER TABLE audit_log PARTITION BY RANGE (YEAR(created_at) * 100 + QUARTER(created_at)) (
    PARTITION p2026q1 VALUES LESS THAN (202602),
    PARTITION p2026q2 VALUES LESS THAN (202603),
    PARTITION p2026q3 VALUES LESS THAN (202604),
    PARTITION p2026q4 VALUES LESS THAN (202701),
    PARTITION p_future VALUES LESS THAN MAXVALUE
);
```

#### 3.2.4 Query Optimization Patterns

- **Dashboard aggregations**: Pre-compute daily snapshots via scheduled cron job into `dashboard_snapshots` table rather than running expensive JOINs on every dashboard load
- **Delinquency lists**: Materialize into `delinquency_snapshots` table (already partially done), add composite index on `(snapshot_date, standing)`
- **Property standings**: Cache computed standings in a `property_standings` materialized table, refresh on payment/arrears changes via trigger or service-level invalidation

```sql
CREATE TABLE dashboard_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    snapshot_date DATE NOT NULL,
    metric_key VARCHAR(100) NOT NULL,
    metric_value DECIMAL(14,2) NOT NULL,
    metadata JSON,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY idx_snap_date_key (snapshot_date, metric_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 3.3 GAS Replacement Strategy

Since GAS has been removed, the system needs native alternatives for the capabilities it previously provided:

| Former GAS Capability | Native Replacement | Status |
|------------------------|--------------------|--------|
| Sheets → DB sync | Removed — DB is sole source of truth | DONE |
| Spreadsheet reports | PHP CSV/XLSX export (PhpSpreadsheet) | IN PROGRESS |
| Scheduled automations | PHP CLI cron scripts | TO DO |
| Email notifications | PHPMailer via Gmail SMTP | DONE |

**Scheduled Automation Architecture** (replaces GAS triggers):

```
cron.d/hoaph-jobs:
  # Run for each active tenant
  */15 * * * *  php /var/www/hoaph/cron/delinquency_check.php
  0 6 1 * *     php /var/www/hoaph/cron/generate_monthly_arrears.php
  0 7 * * 1     php /var/www/hoaph/cron/send_payment_reminders.php
  0 0 * * *     php /var/www/hoaph/cron/snapshot_dashboard.php
  0 1 1 * *     php /var/www/hoaph/cron/generate_dhsud_report.php
```

Each cron script:
1. Loads tenant list from `hoaph_saas_db.saas_tenants WHERE status = 'active'`
2. Iterates tenants, connects to each tenant DB
3. Executes the job with proper error handling and logging
4. Writes results to `cron_job_log` table

---

## 4. Frontend Overhaul Strategy

### 4.1 Module Decomposition (Break the Monolith)

**Goal**: Split `app.js` (~25,000+ lines) into lazy-loaded ES modules without changing any backend API contracts.

#### Phase 1 — Directory Structure

```
app/js/
├── app.js              # Core: router, auth, state manager, API client (~2,000 lines)
├── components/         # Shared UI components
│   ├── DataTable.js    # Reusable sortable/filterable/paginated table
│   ├── Modal.js        # Standardized modal wrapper
│   ├── Toast.js        # Notification toasts
│   ├── FormValidator.js # Client-side validation engine
│   └── ThemeSwitcher.js # Dark/light mode toggle
├── modules/            # Page modules (lazy-loaded)
│   ├── dashboard/
│   │   ├── DashboardPage.js
│   │   └── DashboardCharts.js
│   ├── properties/
│   │   ├── PropertiesPage.js
│   │   └── PropertyDetail.js
│   ├── payments/
│   │   └── PaymentsPage.js
│   ├── maintenance/
│   │   └── MaintenancePage.js
│   ├── bookings/
│   │   └── BookingsPage.js
│   ├── gate-pass/
│   │   └── GatePassPage.js
│   ├── reports/
│   │   └── ReportsPage.js
│   └── ...             # One directory per route
└── utils/
    ├── api.js          # Centralized fetch wrapper with CSRF + error handling
    ├── format.js       # Currency, date, number formatters
    ├── permissions.js  # Client-side permission checks
    └── storage.js      # localStorage/sessionStorage helpers
```

#### Phase 2 — Lazy Loading Router

```javascript
// app.js — new router with dynamic imports
const routes = {
    'dashboard':    () => import('./modules/dashboard/DashboardPage.js'),
    'properties':   () => import('./modules/properties/PropertiesPage.js'),
    'payments':     () => import('./modules/payments/PaymentsPage.js'),
    'maintenance':  () => import('./modules/maintenance/MaintenancePage.js'),
    'bookings':     () => import('./modules/bookings/BookingsPage.js'),
    'gate-pass':    () => import('./modules/gate-pass/GatePassPage.js'),
    'reports':      () => import('./modules/reports/ReportsPage.js'),
    // ...
};

async function router() {
    const [, page, id] = location.hash.match(/^#\/?(\w+)?\/?(.+)?$/) || [];
    const route = page || 'dashboard';

    if (!checkPermission(route)) return renderAccessDenied();
    if (!checkPlanAccess(route)) return renderUpgradePrompt();

    const loader = routes[route];
    if (!loader) return render404();

    const content = document.getElementById('main-content');
    content.innerHTML = '<div class="loading-skeleton"></div>';

    const module = await loader();
    module.render(content, { id, state: App.state });
}
```

#### Phase 3 — Build Pipeline

```json
// package.json
{
  "scripts": {
    "dev": "esbuild app/js/app.js --bundle --outdir=app/dist --splitting --format=esm --sourcemap --watch",
    "build": "esbuild app/js/app.js --bundle --outdir=app/dist --splitting --format=esm --minify --target=es2020"
  }
}
```

**Why esbuild**: Zero-config, sub-second builds, native ES module splitting, no framework lock-in. Keeps the vanilla JS approach while gaining tree-shaking, minification, and code splitting.

### 4.2 CSS Custom Properties Design System

#### Design Token Architecture

```css
/* app/css/tokens.css — Single source of truth for all design tokens */

:root {
    /* === Color Palette === */
    --color-primary-50: #ecfdf5;
    --color-primary-100: #d1fae5;
    --color-primary-200: #a7f3d0;
    --color-primary-300: #6ee7b7;
    --color-primary-400: #34d399;
    --color-primary-500: #10b981;
    --color-primary-600: #065f46;
    --color-primary-700: #064e3b;
    --color-primary-800: #022c22;
    --color-primary-900: #011e18;

    --color-danger-500: #ef4444;
    --color-warning-500: #f59e0b;
    --color-success-500: #22c55e;
    --color-info-500: #3b82f6;

    /* === Semantic Tokens (Light Mode) === */
    --bg-primary: #ffffff;
    --bg-secondary: #f9fafb;
    --bg-tertiary: #f3f4f6;
    --bg-elevated: #ffffff;

    --text-primary: #111827;
    --text-secondary: #6b7280;
    --text-muted: #9ca3af;
    --text-inverse: #ffffff;

    --border-default: #e5e7eb;
    --border-strong: #d1d5db;

    --shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.05);
    --shadow-md: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    --shadow-lg: 0 10px 15px -3px rgb(0 0 0 / 0.1);
    --shadow-xl: 0 20px 25px -5px rgb(0 0 0 / 0.1);

    /* === Spacing Scale === */
    --space-1: 0.25rem;
    --space-2: 0.5rem;
    --space-3: 0.75rem;
    --space-4: 1rem;
    --space-5: 1.25rem;
    --space-6: 1.5rem;
    --space-8: 2rem;
    --space-10: 2.5rem;
    --space-12: 3rem;

    /* === Typography === */
    --font-sans: 'Inter', system-ui, -apple-system, sans-serif;
    --font-mono: 'JetBrains Mono', 'Fira Code', monospace;

    --text-xs: 0.75rem;
    --text-sm: 0.875rem;
    --text-base: 1rem;
    --text-lg: 1.125rem;
    --text-xl: 1.25rem;
    --text-2xl: 1.5rem;
    --text-3xl: 1.875rem;

    /* === Border Radius === */
    --radius-sm: 0.25rem;
    --radius-md: 0.375rem;
    --radius-lg: 0.5rem;
    --radius-xl: 0.75rem;
    --radius-full: 9999px;

    /* === Transitions (GPU-accelerated) === */
    --transition-fast: 150ms cubic-bezier(0.4, 0, 0.2, 1);
    --transition-normal: 250ms cubic-bezier(0.4, 0, 0.2, 1);
    --transition-slow: 350ms cubic-bezier(0.4, 0, 0.2, 1);
    --transition-spring: 500ms cubic-bezier(0.34, 1.56, 0.64, 1);

    /* === Z-Index Scale === */
    --z-dropdown: 100;
    --z-sticky: 200;
    --z-modal-backdrop: 300;
    --z-modal: 400;
    --z-toast: 500;
}

/* === Dark Mode — Override semantic tokens only === */
[data-theme="dark"] {
    --bg-primary: #0f172a;
    --bg-secondary: #1e293b;
    --bg-tertiary: #334155;
    --bg-elevated: #1e293b;

    --text-primary: #f1f5f9;
    --text-secondary: #94a3b8;
    --text-muted: #64748b;

    --border-default: #334155;
    --border-strong: #475569;

    --shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.3);
    --shadow-md: 0 4px 6px -1px rgb(0 0 0 / 0.4);
    --shadow-lg: 0 10px 15px -3px rgb(0 0 0 / 0.5);
    --shadow-xl: 0 20px 25px -5px rgb(0 0 0 / 0.5);
}
```

#### Theme Transition — Hardware Accelerated

```css
/* Smooth theme toggle — only animate color properties */
body,
.card, .sidebar, .navbar, .modal, .table {
    transition:
        background-color var(--transition-normal),
        color var(--transition-normal),
        border-color var(--transition-normal),
        box-shadow var(--transition-normal);
    /* GPU layer promotion for smooth transitions */
    will-change: background-color, color;
}

/* Use transform for motion animations (GPU-accelerated) */
.card-enter {
    opacity: 0;
    transform: translateY(8px);
}
.card-enter-active {
    opacity: 1;
    transform: translateY(0);
    transition: opacity var(--transition-normal), transform var(--transition-spring);
}

/* Sidebar collapse — transform only, no layout thrash */
.sidebar {
    transform: translateX(0);
    transition: transform var(--transition-normal);
    will-change: transform;
}
.sidebar.collapsed {
    transform: translateX(-100%);
}

/* Page transition skeleton */
.loading-skeleton {
    background: linear-gradient(90deg, var(--bg-tertiary) 25%, var(--bg-secondary) 50%, var(--bg-tertiary) 75%);
    background-size: 200% 100%;
    animation: skeleton-pulse 1.5s ease-in-out infinite;
    border-radius: var(--radius-md);
}
@keyframes skeleton-pulse {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
}
```

### 4.3 Mobile-First Responsive Strategy

#### Breakpoint System

```css
/* Mobile-first: base styles are mobile, scale UP */
/* --bp-sm: 640px   — large phones landscape */
/* --bp-md: 768px   — tablets */
/* --bp-lg: 1024px  — small laptops */
/* --bp-xl: 1280px  — desktops */
/* --bp-2xl: 1536px — large monitors */

/* Example: Data table transforms to card list on mobile */
@media (max-width: 767px) {
    .data-table thead { display: none; }
    .data-table tr {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: var(--space-2);
        padding: var(--space-4);
        margin-bottom: var(--space-3);
        background: var(--bg-elevated);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-sm);
    }
    .data-table td::before {
        content: attr(data-label);
        font-weight: 600;
        font-size: var(--text-xs);
        color: var(--text-muted);
        text-transform: uppercase;
    }
}

/* Sidebar: off-canvas on mobile, fixed on desktop */
@media (max-width: 1023px) {
    .sidebar {
        position: fixed;
        z-index: var(--z-modal);
        height: 100dvh;
    }
    .sidebar-backdrop {
        display: block;
        background: rgb(0 0 0 / 0.5);
        backdrop-filter: blur(4px);
    }
}
```

#### Touch Optimization

```css
/* Minimum 44px tap targets (WCAG 2.5.8) */
.btn, .nav-link, .form-control, .dropdown-item {
    min-height: 44px;
    min-width: 44px;
}

/* Prevent 300ms tap delay */
html { touch-action: manipulation; }

/* Pull-to-refresh indicator */
.pull-to-refresh {
    transform: translateY(-100%);
    transition: transform var(--transition-normal);
}
.pull-to-refresh.active {
    transform: translateY(0);
}

/* Bottom navigation bar for mobile (replaces sidebar) */
@media (max-width: 767px) {
    .bottom-nav {
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
        height: 64px;
        background: var(--bg-elevated);
        border-top: 1px solid var(--border-default);
        display: flex;
        justify-content: space-around;
        align-items: center;
        padding-bottom: env(safe-area-inset-bottom);
        z-index: var(--z-sticky);
    }
}
```

### 4.4 Aggressive UI-Level Validation

**Principle**: UI validation is **first-line defense** for UX quality — it NEVER replaces server-side validation.

#### Validation Engine

```javascript
// app/js/components/FormValidator.js
export class FormValidator {
    constructor(form, rules) {
        this.form = form;
        this.rules = rules;
        this.errors = new Map();
        this._bindEvents();
    }

    _bindEvents() {
        // Validate on blur for immediate feedback
        this.form.querySelectorAll('[data-validate]').forEach(field => {
            field.addEventListener('blur', () => this._validateField(field));
            field.addEventListener('input', () => {
                if (this.errors.has(field.name)) {
                    this._validateField(field); // Re-validate on type if previously invalid
                }
            });
        });

        // Prevent submit if invalid
        this.form.addEventListener('submit', (e) => {
            if (!this.validateAll()) {
                e.preventDefault();
                this._focusFirstError();
            }
        });
    }

    _validateField(field) {
        const rules = this.rules[field.name];
        if (!rules) return true;

        for (const rule of rules) {
            const error = rule.check(field.value, field);
            if (error) {
                this._showError(field, error);
                this.errors.set(field.name, error);
                return false;
            }
        }

        this._clearError(field);
        this.errors.delete(field.name);
        return true;
    }

    _showError(field, message) {
        field.classList.add('is-invalid');
        field.classList.remove('is-valid');
        let feedback = field.parentElement.querySelector('.invalid-feedback');
        if (!feedback) {
            feedback = document.createElement('div');
            feedback.className = 'invalid-feedback';
            field.parentElement.appendChild(feedback);
        }
        feedback.textContent = message;
        // Announce to screen readers
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', feedback.id ||= `err-${field.name}`);
        feedback.id = `err-${field.name}`;
    }

    _clearError(field) {
        field.classList.remove('is-invalid');
        field.classList.add('is-valid');
        field.removeAttribute('aria-invalid');
        const feedback = field.parentElement.querySelector('.invalid-feedback');
        if (feedback) feedback.remove();
    }

    _focusFirstError() {
        const firstInvalid = this.form.querySelector('.is-invalid');
        if (firstInvalid) {
            firstInvalid.focus();
            firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }

    validateAll() {
        let valid = true;
        this.form.querySelectorAll('[data-validate]').forEach(field => {
            if (!this._validateField(field)) valid = false;
        });
        return valid;
    }
}

// Standard validation rules library
export const Rules = {
    required: (msg = 'This field is required') => ({
        check: (v) => (!v || !v.trim()) ? msg : null
    }),
    email: (msg = 'Invalid email address') => ({
        check: (v) => v && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v) ? msg : null
    }),
    minLength: (n, msg) => ({
        check: (v) => v && v.length < n ? (msg || `Minimum ${n} characters`) : null
    }),
    phone: (msg = 'Invalid Philippine phone number') => ({
        check: (v) => v && !/^(\+63|0)9\d{9}$/.test(v.replace(/\s/g, '')) ? msg : null
    }),
    money: (msg = 'Invalid amount') => ({
        check: (v) => v && (isNaN(parseFloat(v)) || parseFloat(v) < 0) ? msg : null
    }),
    date: (msg = 'Invalid date') => ({
        check: (v) => v && isNaN(Date.parse(v)) ? msg : null
    }),
    matchField: (otherName, msg = 'Fields do not match') => ({
        check: (v, field) => {
            const other = field.form?.querySelector(`[name="${otherName}"]`);
            return other && v !== other.value ? msg : null;
        }
    })
};
```

#### Validation UX Patterns

| Pattern | Implementation |
|---------|----------------|
| **Inline on blur** | Validate immediately when user leaves a field |
| **Optimistic on input** | Re-validate while typing only if field was previously invalid |
| **Submit gate** | Disable submit button until all required fields pass client-side checks |
| **Visual indicators** | Green checkmark for valid, red border + message for invalid |
| **Scroll to first error** | Auto-scroll + focus on first invalid field on submit attempt |
| **Field-specific formatting** | Auto-format phone numbers, currency, dates as user types |
| **Debounced uniqueness** | Debounce 500ms checks for email/username uniqueness against API |

---

## 5. Future Feature Pipeline

### Feature #62: DHSUD-Compliant Financial Transparency Reports

**DHSUD Requirement Reference**: DHSUD Administrative Order No. 2020-003 and RA 9904 (Magna Carta for Homeowners Associations) mandate quarterly financial transparency reports including: Statement of Receipts and Disbursements, Balance Sheet, Aging of Receivables, and Budget vs. Actuals.

#### 5.1.1 Database Changes

```sql
-- Migration: 004_dhsud_financial_reports.sql
-- Database: Tenant DB

-- Report generation tracking
CREATE TABLE dhsud_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_type ENUM(
        'receipts_disbursements',
        'balance_sheet',
        'aging_receivables',
        'budget_vs_actuals',
        'annual_audit',
        'quarterly_summary'
    ) NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    fiscal_year SMALLINT NOT NULL,
    fiscal_quarter TINYINT COMMENT '1-4 for quarterly, NULL for annual',
    status ENUM('draft', 'generated', 'reviewed', 'submitted', 'archived') DEFAULT 'draft',
    generated_by INT NOT NULL COMMENT 'FK to users.id',
    reviewed_by INT COMMENT 'FK to users.id (treasurer/auditor sign-off)',
    submitted_at DATETIME COMMENT 'Date submitted to DHSUD',
    file_path VARCHAR(500) COMMENT 'Path to generated PDF',
    report_data JSON COMMENT 'Structured report data snapshot',
    notes TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_dhsud_type_period (report_type, fiscal_year, fiscal_quarter),
    INDEX idx_dhsud_status (status),
    CONSTRAINT fk_dhsud_generated_by FOREIGN KEY (generated_by) REFERENCES users(id),
    CONSTRAINT fk_dhsud_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chart of Accounts DHSUD mapping
ALTER TABLE chart_of_accounts
    ADD COLUMN dhsud_category ENUM(
        'association_dues',
        'penalties_interest',
        'facility_income',
        'other_income',
        'salaries_wages',
        'utilities',
        'maintenance_repairs',
        'security',
        'insurance',
        'administrative',
        'depreciation',
        'other_expenses',
        'capital_expenditure'
    ) AFTER account_type,
    ADD COLUMN dhsud_line_item VARCHAR(100) AFTER dhsud_category;

-- Aging buckets snapshot for point-in-time reporting
CREATE TABLE receivables_aging_snapshots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    property_id INT NOT NULL,
    current_amount DECIMAL(12,2) DEFAULT 0.00,
    days_30 DECIMAL(12,2) DEFAULT 0.00,
    days_60 DECIMAL(12,2) DEFAULT 0.00,
    days_90 DECIMAL(12,2) DEFAULT 0.00,
    days_120_plus DECIMAL(12,2) DEFAULT 0.00,
    total DECIMAL(12,2) DEFAULT 0.00,
    CONSTRAINT fk_aging_report FOREIGN KEY (report_id) REFERENCES dhsud_reports(id) ON DELETE CASCADE,
    INDEX idx_aging_report (report_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

**Rollback**: `rollback_004_dhsud_financial_reports.sql`
```sql
DROP TABLE IF EXISTS receivables_aging_snapshots;
DROP TABLE IF EXISTS dhsud_reports;
ALTER TABLE chart_of_accounts DROP COLUMN IF EXISTS dhsud_category, DROP COLUMN IF EXISTS dhsud_line_item;
```

#### 5.1.2 Backend Logic

**New module**: `app/php/modules/dhsud_reports.php`

| Action | Handler | Description |
|--------|---------|-------------|
| `generate_dhsud_report` | `handle_generate_dhsud_report()` | Aggregates financial data for period, computes all report sections, stores snapshot in `dhsud_reports.report_data` JSON, generates PDF |
| `get_dhsud_reports` | `handle_get_dhsud_reports()` | List generated reports with filters (type, year, quarter, status) |
| `get_dhsud_report_detail` | `handle_get_dhsud_report_detail()` | Full report data + aging breakdown |
| `review_dhsud_report` | `handle_review_dhsud_report()` | Mark reviewed by treasurer/auditor |
| `submit_dhsud_report` | `handle_submit_dhsud_report()` | Mark submitted, update status |
| `download_dhsud_report` | `handle_download_dhsud_report()` | Stream PDF file |
| `get_dhsud_coa_mapping` | `handle_get_dhsud_coa_mapping()` | Get/update chart of accounts → DHSUD category mapping |
| `update_dhsud_coa_mapping` | `handle_update_dhsud_coa_mapping()` | Save DHSUD category assignments for COA entries |

**Report computation flow** (in `DhsudReportService`):
1. **Receipts & Disbursements**: Query `payments` (receipts) + `expenses` (disbursements) grouped by `dhsud_category` via COA mapping, for the reporting period
2. **Balance Sheet**: Pull from `chart_of_accounts` balances — assets, liabilities, equity as of period end
3. **Aging of Receivables**: Compute per-property aging buckets (current, 30, 60, 90, 120+ days) from `arrears` table using `billing_period` date math, all with `bcmath`
4. **Budget vs. Actuals**: Join `budget` (planned) with actual `expenses` + `payments` grouped by budget category

**PDF Generation**: Extend existing `pdf_generators.php` with DHSUD-formatted templates:
- Official header with HOA registration number, DHSUD certification
- Standardized tables per DHSUD format guidelines
- Signature blocks for President, Treasurer, Auditor
- Water-marked DRAFT for unreviewed reports

**Permissions required**: `generate_dhsud_report` → `superadmin`, `admin`, `auditor`; `review_dhsud_report` → `auditor`

#### 5.1.3 Frontend Component

**Page**: `#/dhsud-reports`

```
┌─────────────────────────────────────────────────────┐
│  DHSUD Financial Reports                            │
│                                                     │
│  [Year ▾] [Quarter ▾] [Type ▾]  [+ Generate Report] │
│                                                     │
│  ┌─────────┬──────────┬─────────┬────────┬────────┐│
│  │ Period  │ Type     │ Status  │ By     │ Action ││
│  ├─────────┼──────────┼─────────┼────────┼────────┤│
│  │ Q1 2026 │ Receipts │ Draft   │ Admin  │ 📄 👁 ││
│  │ Q1 2026 │ Aging    │ Reviewed│ Audit  │ 📄 📤 ││
│  └─────────┴──────────┴─────────┴────────┴────────┘│
│                                                     │
│  ┌─────────── COA Mapping ──────────────────────┐  │
│  │ Map your Chart of Accounts to DHSUD          │  │
│  │ categories for accurate report generation     │  │
│  │ [Configure Mapping →]                         │  │
│  └───────────────────────────────────────────────┘  │
└─────────────────────────────────────────────────────┘
```

**Mobile view**: Report cards with swipe actions (view, download, submit).

---

### Feature #63: QR Code Gate Pass System

**Use case**: Visitors and delivery personnel receive a time-limited QR code pass that guards scan at the gate for entry/exit logging.

#### 5.2.1 Database Changes

```sql
-- Migration: 005_qr_gate_pass.sql
-- Database: Tenant DB

CREATE TABLE gate_passes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pass_code VARCHAR(64) NOT NULL UNIQUE COMMENT 'bin2hex(random_bytes(16)) — QR payload',
    pass_type ENUM('visitor', 'delivery', 'contractor', 'service', 'event') NOT NULL,
    property_id INT NOT NULL COMMENT 'Destination property',
    requested_by INT NOT NULL COMMENT 'FK to users.id (homeowner who requested)',
    visitor_name VARCHAR(200) NOT NULL,
    visitor_phone VARCHAR(20),
    visitor_id_type VARCHAR(50) COMMENT 'Government ID type',
    visitor_id_number VARCHAR(50) COMMENT 'Last 4 digits only',
    vehicle_plate VARCHAR(20),
    vehicle_description VARCHAR(200),
    purpose VARCHAR(500),
    valid_from DATETIME NOT NULL,
    valid_until DATETIME NOT NULL,
    max_entries TINYINT DEFAULT 1 COMMENT 'How many times this pass can be scanned for entry',
    entry_count TINYINT DEFAULT 0,
    status ENUM('active', 'used', 'expired', 'revoked') DEFAULT 'active',
    approved_by INT COMMENT 'FK to users.id — NULL if auto-approved',
    notes TEXT,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gp_code (pass_code),
    INDEX idx_gp_status_valid (status, valid_from, valid_until),
    INDEX idx_gp_prop (property_id),
    INDEX idx_gp_requestor (requested_by),
    CONSTRAINT fk_gp_property FOREIGN KEY (property_id) REFERENCES properties(id),
    CONSTRAINT fk_gp_requestor FOREIGN KEY (requested_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE gate_pass_scans (
    id INT AUTO_INCREMENT PRIMARY KEY,
    gate_pass_id INT NOT NULL,
    scan_type ENUM('entry', 'exit') NOT NULL,
    scanned_by INT COMMENT 'FK to users.id (guard who scanned)',
    scanned_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    scan_location VARCHAR(100) COMMENT 'Gate name/number',
    scan_method ENUM('qr', 'manual') DEFAULT 'qr',
    photo_path VARCHAR(500) COMMENT 'Optional photo of visitor',
    notes TEXT,
    CONSTRAINT fk_gps_pass FOREIGN KEY (gate_pass_id) REFERENCES gate_passes(id),
    INDEX idx_gps_pass (gate_pass_id),
    INDEX idx_gps_time (scanned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Gate pass settings (inserted into settings table)
INSERT INTO settings (setting_key, setting_value, setting_group) VALUES
    ('gate_pass_auto_approve', '1', 'gate_pass'),
    ('gate_pass_max_duration_hours', '24', 'gate_pass'),
    ('gate_pass_require_id', '0', 'gate_pass'),
    ('gate_pass_require_vehicle', '0', 'gate_pass'),
    ('gate_pass_default_max_entries', '1', 'gate_pass')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
```

#### 5.2.2 Backend Logic

**New module**: `app/php/modules/gate_passes.php`

| Action | Handler | Description |
|--------|---------|-------------|
| `create_gate_pass` | `handle_create_gate_pass()` | Homeowner creates a pass; generates `pass_code` with `bin2hex(random_bytes(16))`, validates property ownership |
| `get_gate_passes` | `handle_get_gate_passes()` | List passes with filters (status, type, property, date range) |
| `get_gate_pass_detail` | `handle_get_gate_pass_detail()` | Full pass info + scan history |
| `revoke_gate_pass` | `handle_revoke_gate_pass()` | Cancel an active pass |
| `scan_gate_pass` | `handle_scan_gate_pass()` | Guard scans QR → validates pass_code, checks expiry + entry_count, logs scan, increments counter |
| `get_gate_log` | `handle_get_gate_log()` | Guard/admin view of all scans with date filters |
| `approve_gate_pass` | `handle_approve_gate_pass()` | Manual approval (when auto-approve is off) |
| `get_gate_pass_qr` | `handle_get_gate_pass_qr()` | Returns QR code image (server-side generation using `chillerlan/php-qrcode` or `endroid/qr-code`) |

**QR Code payload format**:
```
https://{slug}.hoaph.site/gate?code={pass_code}
```

**Security considerations**:
- `pass_code` is cryptographically random — not sequential, not guessable
- QR validation requires active guard session (officer portal token auth)
- Expired/revoked/over-limit passes are rejected with clear reason
- Visitor ID numbers are stored as last-4-digits only (PII minimization)
- Rate limit: max 10 passes per property per day (configurable)

**Guard scanner flow**:
1. Guard opens officer portal → QR scanner page
2. Device camera scans QR code → extracts `pass_code`
3. API call to `scan_gate_pass` with `pass_code` + `scan_type` (entry/exit)
4. Backend validates → returns visitor details + property info + approval status
5. Guard confirms → scan is logged

#### 5.2.3 Frontend Components

**Homeowner view** (`#/gate-passes`):
- Form to create pass (visitor name, type, date/time range, vehicle info)
- Active passes list with QR code display (tap to enlarge)
- Pass history with scan timeline
- Share button (generates shareable link or downloadable QR image)

**Guard view** (Officer Portal):
- Full-screen QR scanner using `navigator.mediaDevices.getUserMedia()`
- Manual code entry fallback
- Scan result card: ✅ APPROVED / ❌ DENIED with visitor details
- Today's log with entry/exit status

**Mobile optimization**:
- Camera-first interface for guard scanner
- Swipe gestures for entry/exit toggle
- Offline queue: if network is down, scans are queued in IndexedDB and synced when connection restores

---

### Feature #64: Visual Calendar Module for Facility Bookings

**Enhancement of existing `bookings.php` module** with a proper calendar UI.

#### 5.3.1 Database Changes

```sql
-- Migration: 006_facility_calendar.sql
-- Database: Tenant DB

-- Facilities master (may already exist — CREATE IF NOT EXISTS)
CREATE TABLE IF NOT EXISTS facilities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    description TEXT,
    location VARCHAR(200),
    capacity INT,
    hourly_rate DECIMAL(12,2) DEFAULT 0.00,
    half_day_rate DECIMAL(12,2) DEFAULT 0.00,
    full_day_rate DECIMAL(12,2) DEFAULT 0.00,
    deposit_amount DECIMAL(12,2) DEFAULT 0.00,
    min_advance_hours INT DEFAULT 24 COMMENT 'Minimum hours before booking start',
    max_advance_days INT DEFAULT 90 COMMENT 'Maximum days in advance',
    operating_hours_start TIME DEFAULT '06:00:00',
    operating_hours_end TIME DEFAULT '22:00:00',
    is_active TINYINT(1) DEFAULT 1,
    color VARCHAR(7) DEFAULT '#10b981' COMMENT 'Calendar display color',
    photo_path VARCHAR(500),
    rules TEXT COMMENT 'Usage rules / terms',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Blocked/maintenance periods
CREATE TABLE facility_blocked_dates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    facility_id INT NOT NULL,
    blocked_from DATETIME NOT NULL,
    blocked_until DATETIME NOT NULL,
    reason VARCHAR(500),
    created_by INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_fbd_facility FOREIGN KEY (facility_id) REFERENCES facilities(id),
    INDEX idx_fbd_range (facility_id, blocked_from, blocked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Enhance existing bookings table
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS booking_type ENUM('hourly', 'half_day', 'full_day') DEFAULT 'full_day',
    ADD COLUMN IF NOT EXISTS start_time TIME AFTER start_date,
    ADD COLUMN IF NOT EXISTS end_time TIME AFTER end_date,
    ADD COLUMN IF NOT EXISTS computed_fee DECIMAL(12,2) DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS deposit_paid DECIMAL(12,2) DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS deposit_refunded DECIMAL(12,2) DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS recurrence_rule VARCHAR(200) COMMENT 'iCal RRULE for recurring bookings',
    ADD COLUMN IF NOT EXISTS parent_booking_id INT COMMENT 'FK to bookings.id for recurring instances',
    ADD COLUMN IF NOT EXISTS color VARCHAR(7) COMMENT 'Override calendar color';
```

#### 5.3.2 Backend Logic

**Enhanced module**: `app/php/modules/bookings.php` (extend existing)

| Action | Handler | Description |
|--------|---------|-------------|
| `get_calendar_events` | `handle_get_calendar_events()` | Returns bookings as calendar events (FullCalendar format) with date range filtering |
| `check_availability` | `handle_check_availability()` | Real-time availability check — cross-references bookings + blocked_dates for a facility/time slot |
| `get_facilities` | `handle_get_facilities()` | Facility list with availability summary |
| `manage_facility` | `handle_manage_facility()` | CRUD for facilities |
| `block_facility_dates` | `handle_block_facility_dates()` | Admin blocks dates for maintenance |
| `get_booking_conflicts` | `handle_get_booking_conflicts()` | Pre-submit conflict detection |

**Conflict detection logic**:
```sql
-- Check overlapping bookings for same facility
SELECT id FROM bookings
WHERE facility_id = ?
  AND status IN ('approved', 'pending')
  AND start_date <= ? AND end_date >= ?
  AND (start_time IS NULL OR (start_time < ? AND end_time > ?))
LIMIT 1;

-- Check blocked dates
SELECT id FROM facility_blocked_dates
WHERE facility_id = ?
  AND blocked_from <= ? AND blocked_until >= ?
LIMIT 1;
```

**Fee computation** (in service, using `bcmath`):
- Hourly: `bcmul($hourly_rate, $hours, 2)`
- Half-day: flat `$half_day_rate`
- Full-day: flat `$full_day_rate`
- Multi-day: `bcmul($full_day_rate, $days, 2)`

#### 5.3.3 Frontend Component

**Page**: `#/bookings` (enhanced)

```
┌──────────────────────────────────────────────────────┐
│  Facility Bookings                                   │
│                                                      │
│  [Month ◀ April 2026 ▶] [Day|Week|Month] [+ Book]   │
│  Filter: [All Facilities ▾]                          │
│                                                      │
│  ┌──┬──┬──┬──┬──┬──┬──┐                             │
│  │Mo│Tu│We│Th│Fr│Sa│Su│  ← FullCalendar integration  │
│  ├──┼──┼──┼──┼──┼──┼──┤                             │
│  │  │  │ 1│ 2│ 3│ 4│ 5│                             │
│  │  │  │  │🟢│  │🔵│  │  ← Color-coded by facility  │
│  ├──┼──┼──┼──┼──┼──┼──┤                             │
│  │ 6│ 7│ 8│ 9│10│11│12│                             │
│  │  │🔴│  │  │🟢│  │  │  🔴 = blocked/maintenance   │
│  └──┴──┴──┴──┴──┴──┴──┘                             │
│                                                      │
│  Upcoming:                                           │
│  ┌───────────────────────────────────────┐           │
│  │ 🟢 Clubhouse │ Apr 9, 2-6PM │ Pending │           │
│  │ 🔵 Court     │ Apr 11, 8AM  │ Approved│           │
│  └───────────────────────────────────────┘           │
└──────────────────────────────────────────────────────┘
```

**FullCalendar configuration**:
- Already included as a dependency — wire to `get_calendar_events` endpoint
- Event click → booking detail modal with edit/cancel actions
- Drag-to-create on desktop, tap-to-create on mobile
- Day view shows hourly slots with availability indicators

**Mobile calendar**:
- Week view default on mobile (month view too cramped)
- Swipe left/right for navigation
- Bottom sheet for booking details (slide up from bottom)
- Floating action button for new booking

---

### Feature #65: Real-Time Maintenance Ticketing Dashboard

**Enhancement of existing `maintenance.php` module** with a Kanban-style dashboard.

#### 5.4.1 Database Changes

```sql
-- Migration: 007_maintenance_dashboard.sql
-- Database: Tenant DB

-- Enhance existing maintenance_requests
ALTER TABLE maintenance_requests
    ADD COLUMN IF NOT EXISTS priority ENUM('low', 'medium', 'high', 'urgent') DEFAULT 'medium',
    ADD COLUMN IF NOT EXISTS category ENUM(
        'plumbing', 'electrical', 'structural', 'landscaping', 'pest_control',
        'road_repair', 'drainage', 'lighting', 'gate_barrier', 'common_area',
        'other'
    ) DEFAULT 'other',
    ADD COLUMN IF NOT EXISTS estimated_cost DECIMAL(12,2),
    ADD COLUMN IF NOT EXISTS actual_cost DECIMAL(12,2),
    ADD COLUMN IF NOT EXISTS assigned_to INT COMMENT 'FK to users.id (staff/contractor)',
    ADD COLUMN IF NOT EXISTS due_date DATE,
    ADD COLUMN IF NOT EXISTS resolved_at DATETIME,
    ADD COLUMN IF NOT EXISTS satisfaction_rating TINYINT COMMENT '1-5 from requester',
    ADD COLUMN IF NOT EXISTS satisfaction_comment TEXT,
    ADD COLUMN IF NOT EXISTS is_recurring TINYINT(1) DEFAULT 0,
    ADD COLUMN IF NOT EXISTS recurrence_interval_days INT,
    ADD COLUMN IF NOT EXISTS parent_ticket_id INT COMMENT 'FK for recurring instances',
    ADD COLUMN IF NOT EXISTS sla_hours INT COMMENT 'SLA target from settings';

-- Maintenance activity log (ticket timeline)
CREATE TABLE maintenance_activities (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    activity_type ENUM(
        'created', 'assigned', 'status_change', 'priority_change',
        'comment', 'photo_added', 'cost_update', 'due_date_set',
        'escalated', 'resolved', 'reopened', 'rated'
    ) NOT NULL,
    description TEXT,
    old_value VARCHAR(200),
    new_value VARCHAR(200),
    performed_by INT NOT NULL,
    photo_path VARCHAR(500),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ma_request FOREIGN KEY (request_id) REFERENCES maintenance_requests(id),
    CONSTRAINT fk_ma_user FOREIGN KEY (performed_by) REFERENCES users(id),
    INDEX idx_ma_request (request_id),
    INDEX idx_ma_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SLA configuration
INSERT INTO settings (setting_key, setting_value, setting_group) VALUES
    ('maintenance_sla_urgent_hours', '4', 'maintenance'),
    ('maintenance_sla_high_hours', '24', 'maintenance'),
    ('maintenance_sla_medium_hours', '72', 'maintenance'),
    ('maintenance_sla_low_hours', '168', 'maintenance'),
    ('maintenance_auto_escalate', '1', 'maintenance'),
    ('maintenance_satisfaction_enabled', '1', 'maintenance')
ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
```

#### 5.4.2 Backend Logic

**Enhanced module**: `app/php/modules/maintenance.php` (extend existing)

| Action | Handler | Description |
|--------|---------|-------------|
| `get_maintenance_board` | `handle_get_maintenance_board()` | Kanban board data: tickets grouped by status (open, assigned, in_progress, resolved, closed) |
| `get_maintenance_dashboard_stats` | `handle_get_maintenance_dashboard_stats()` | Aggregated metrics: open count, avg resolution time, SLA compliance %, by category/priority |
| `assign_maintenance` | `handle_assign_maintenance()` | Assign ticket to staff member + log activity |
| `update_maintenance_status` | `handle_update_maintenance_status()` | Move ticket between columns + log activity |
| `add_maintenance_activity` | `handle_add_maintenance_activity()` | Add comment, photo, or cost update to timeline |
| `rate_maintenance` | `handle_rate_maintenance()` | Homeowner satisfaction rating after resolution |
| `get_maintenance_timeline` | `handle_get_maintenance_timeline()` | Full activity log for a ticket |
| `escalate_maintenance` | `handle_escalate_maintenance()` | Bump priority + notify admin |
| `get_maintenance_sla_report` | `handle_get_maintenance_sla_report()` | SLA compliance metrics over time |

**SLA Engine** (cron-based):
```php
// cron/maintenance_sla_check.php — runs every 15 minutes
// For each active tenant:
// 1. Find tickets where NOW() > created_at + sla_hours AND status NOT IN ('resolved', 'closed')
// 2. Auto-escalate priority: low→medium→high→urgent
// 3. Log escalation activity
// 4. Send notification to admin/assignee
```

**Real-time updates** (without WebSockets — pragmatic approach):
- **Polling**: Dashboard polls `get_maintenance_board` every 30 seconds
- **ETags**: Backend returns `ETag` header based on `MAX(updated_at)` from maintenance_requests; client sends `If-None-Match`, server returns `304 Not Modified` if unchanged — zero payload on no-change polls
- **Future**: When traffic justifies, add Server-Sent Events (SSE) endpoint for push updates

#### 5.4.3 Frontend Component

**Page**: `#/maintenance` (redesigned)

```
┌──────────────────────────────────────────────────────────────┐
│  Maintenance Dashboard                     [+ New Ticket]   │
│                                                              │
│  ┌──────────┬──────────┬──────────┬──────────┐              │
│  │ Open: 12 │ SLA: 87% │ Avg: 2.3d│ CSAT: 4.2│              │
│  └──────────┴──────────┴──────────┴──────────┘              │
│                                                              │
│  [Board View | List View | Calendar View]                    │
│                                                              │
│  ┌──────────┐ ┌──────────┐ ┌──────────┐ ┌──────────┐       │
│  │  OPEN    │ │ ASSIGNED │ │IN PROGRESS│ │ RESOLVED │       │
│  │  (5)     │ │  (3)     │ │  (2)     │ │  (4)     │       │
│  ├──────────┤ ├──────────┤ ├──────────┤ ├──────────┤       │
│  │ 🔴 #142  │ │ 🟡 #139  │ │ 🟢 #137  │ │ ✅ #135  │       │
│  │ Gate     │ │ Plumbing │ │ Lighting │ │ Road     │       │
│  │ Barrier  │ │ B3-L5    │ │ Park     │ │ Phase 2  │       │
│  │ 2h ago   │ │ @Juan    │ │ @Maria   │ │ Rated 5⭐│       │
│  │ ⏰ SLA!  │ │ Due tmrw │ │ 60%      │ │          │       │
│  ├──────────┤ ├──────────┤ ├──────────┤ ├──────────┤       │
│  │ 🟡 #141  │ │ 🟡 #138  │ │ 🟢 #136  │ │ ✅ #134  │       │
│  │ Drainage │ │ Electric │ │ Pest     │ │ Struct.  │       │
│  │ Phase 1  │ │ Clubhse  │ │ B7       │ │ Rated 4⭐│       │
│  └──────────┘ └──────────┘ └──────────┘ └──────────┘       │
│                                                              │
│  ┌─────────── Ticket Detail (slide-out panel) ───────────┐  │
│  │ #142 — Gate Barrier Malfunction                 🔴 URG │  │
│  │ Location: Main Gate │ Reported by: Owner B1-L2        │  │
│  │ Assigned: — │ SLA: 2h remaining ⏰                     │  │
│  │                                                       │  │
│  │ Timeline:                                             │  │
│  │ ├─ 10:30 Created by Juan Dela Cruz                    │  │
│  │ ├─ 10:31 📷 Photo attached                            │  │
│  │ ├─ 10:45 Priority escalated: high → urgent            │  │
│  │ └─ [Add comment...] [📷] [Assign ▾] [Status ▾]       │  │
│  └───────────────────────────────────────────────────────┘  │
└──────────────────────────────────────────────────────────────┘
```

**Kanban board interactions**:
- **Drag-and-drop**: Desktop — drag ticket cards between columns to change status
- **Tap + select**: Mobile — tap card → bottom sheet with status picker
- **Color coding**: Priority-based card borders (🔴 urgent, 🟡 high, 🟢 medium, ⚪ low)
- **SLA indicators**: Countdown badge when approaching SLA deadline, pulsing ⏰ when breached
- **Filter bar**: By priority, category, assignee, property, date range

**Ticket detail panel**:
- Slide-out panel on desktop (right side, 400px)
- Full-screen bottom sheet on mobile
- Activity timeline with photos, comments, status changes
- Inline comment box with photo attachment
- Assignment dropdown with staff list
- Cost tracking fields
- Satisfaction rating widget (star rating) — visible to ticket creator after resolution

**Real-time UX**:
- 30-second polling with ETag-based caching
- New ticket toast notification when board updates
- Optimistic UI: status changes update locally immediately, revert on API error
- Badge count on sidebar nav item showing open ticket count

---

## 6. Migration & Rollout Strategy

### 6.1 Implementation Phases

```
Phase 1: Foundation (Weeks 1-4)
├── PHP middleware extraction
├── Migration runner implementation
├── Index optimization (apply to all tenant DBs)
├── CSS design tokens + theme system
└── Frontend build pipeline (esbuild)

Phase 2: Module Decomposition (Weeks 5-8)
├── app.js split into ES modules (incremental — start with dashboard)
├── DataTable component (replaces repeated table code)
├── FormValidator component
├── Mobile-first responsive overhaul
└── Bottom navigation for mobile

Phase 3: Feature #62 — DHSUD Reports (Weeks 9-11)
├── Database: 004_dhsud_financial_reports.sql
├── Backend: dhsud_reports.php + DhsudReportService
├── Frontend: ReportsPage module
├── PDF generation + DHSUD templates
└── Testing + security review

Phase 4: Feature #63 — QR Gate Pass (Weeks 12-14)
├── Database: 005_qr_gate_pass.sql
├── Backend: gate_passes.php
├── Frontend: GatePassPage + Guard scanner
├── QR generation + camera integration
└── Testing + security review

Phase 5: Feature #64 — Facility Calendar (Weeks 15-17)
├── Database: 006_facility_calendar.sql
├── Backend: bookings.php enhancements
├── Frontend: FullCalendar integration
├── Availability engine + conflict detection
└── Testing + security review

Phase 6: Feature #65 — Maintenance Dashboard (Weeks 18-20)
├── Database: 007_maintenance_dashboard.sql
├── Backend: maintenance.php enhancements
├── Frontend: Kanban board + ticket detail
├── SLA engine + cron job
├── Polling + ETag caching
└── Testing + security review
```

### 6.2 Tenant Database Migration Strategy

Since each tenant has their own database, schema changes must be rolled out across all tenants:

```php
// migrations/runner.php apply-all-tenants
// 1. Get list of active tenants from saas_db
// 2. For each tenant:
//    a. Connect to tenant DB
//    b. Check schema_migrations table
//    c. Apply pending migrations in order
//    d. Log result
// 3. Report: X tenants updated, Y skipped (already current), Z failed
```

**Safety rules**:
- Always run against staging/demo tenant first
- Migrations must be idempotent (use `IF NOT EXISTS`, `IF EXISTS`)
- Every forward migration has a rollback in `rollback_*.sql`
- Large ALTER TABLE operations: run during low-traffic hours, use `pt-online-schema-change` for tables > 1M rows

### 6.3 Feature Flags

New features behind settings flags to enable gradual rollout:

```sql
INSERT INTO settings (setting_key, setting_value, setting_group) VALUES
    ('module_dhsud_reports_enabled', '0', 'modules'),
    ('module_gate_passes_enabled', '0', 'modules'),
    ('module_facility_calendar_enabled', '0', 'modules'),
    ('module_maintenance_dashboard_enabled', '0', 'modules');
```

Enable per-tenant via SaaS admin or per-plan basis.

---

## 7. Progress Tracker

| ID | Feature / Task | Status | Phase | Notes |
|----|---------------|--------|-------|-------|
| A1 | PHP middleware extraction | DONE | 1 | `app/php/middleware/` — 4 files; api.php wired |
| A2 | Migration runner | DONE | 1 | `migrations/runner.php` + `004_schema_migrations.sql` |
| A3 | Index optimization | DONE | 1 | `005_performance_indexes.sql` (20 indexes, 8 tables) |
| A4 | CSS design tokens | DONE | 1 | `app/css/tokens.css` wired into `app/index.html` |
| A5 | esbuild pipeline | DONE | 1 | `package.json` — dev/build/analyze scripts |
| B1 | app.js module split | NOT STARTED | 2 | |
| B2 | DataTable component | NOT STARTED | 2 | |
| B3 | FormValidator component | NOT STARTED | 2 | |
| B4 | Mobile-first responsive | NOT STARTED | 2 | |
| B5 | Bottom navigation | NOT STARTED | 2 | |
| F62 | DHSUD Financial Reports | NOT STARTED | 3 | Roadmap #62 |
| F63 | QR Gate Pass System | NOT STARTED | 4 | Roadmap #63 |
| F64 | Facility Calendar | NOT STARTED | 5 | Roadmap #64 |
| F65 | Maintenance Dashboard | NOT STARTED | 6 | Roadmap #65 |

---

*This is a living document. Update the Progress Tracker as items are implemented.*
*Each feature implementation must follow the `/implement-db-feature` skill: Schema → Backend → Security Gate → Frontend → Tests.*
*All backend changes require `@security-reviewer` audit before frontend work begins.*
