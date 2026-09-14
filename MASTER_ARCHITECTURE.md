# La Belle HOA System — Master Architecture & Business Logic

**Document Version**: 1.0
**Date**: April 18, 2026
**Scope**: Complete system architecture, every process, every formula, every data flow

---

## Table of Contents

1. [System Overview](#1-system-overview)
2. [Infrastructure & Deployment](#2-infrastructure--deployment)
3. [Multi-Tenant Architecture](#3-multi-tenant-architecture)
4. [SaaS Platform Layer](#4-saas-platform-layer)
5. [Tenant Application Layer](#5-tenant-application-layer)
6. [Database Schema (Complete)](#6-database-schema-complete)
7. [Authentication & Security](#7-authentication--security)
8. [Permission System (RBAC)](#8-permission-system-rbac)
9. [Billing & Financial Engine](#9-billing--financial-engine)
10. [Payment Processing](#10-payment-processing)
11. [Accounting Engine](#11-accounting-engine)
12. [Delinquency & Standing](#12-delinquency--standing)
13. [Construction Permits & Bonds](#13-construction-permits--bonds)
14. [Community Modules](#14-community-modules)
15. [QR Gate Pass System](#15-qr-gate-pass-system)
16. [Facility Booking & Calendar](#16-facility-booking--calendar)
17. [Maintenance Ticketing & SLA](#17-maintenance-ticketing--sla)
18. [DHSUD Compliance Reports](#18-dhsud-compliance-reports)
19. [Frontend Architecture](#19-frontend-architecture)
20. [Platform Admin Panel](#20-platform-admin-panel)
21. [API Reference (Complete)](#21-api-reference-complete)
22. [Feature Roadmap](#22-feature-roadmap)

---

## 1. System Overview

### 1.1 What It Is

La Belle HOA is a multi-tenant SaaS platform for Philippine Homeowners Associations (HOAs). It manages property records, billing, payments, accounting, community operations, and regulatory compliance under DHSUD (Department of Human Settlements and Urban Development) and RA 9904 (Magna Carta for Homeowners Associations).

### 1.2 Technology Stack

| Layer | Technology |
|-------|-----------|
| **Backend** | PHP 8.3 (procedural + service layer) |
| **Database** | MySQL 8 (InnoDB, utf8mb4) |
| **Frontend** | Vanilla JavaScript, Bootstrap 5, Chart.js 4.4 |
| **Payment Gateway** | PayMongo (Philippines) |
| **Email** | PHPMailer via SMTP (Gmail App Passwords / custom SMTP) |
| **PDF** | TCPDF (statements, receipts, letters) |
| **QR Codes** | PHP QR code library (gate passes) |
| **Web Server** | Apache 2 (Ubuntu VPS) |
| **SSL** | Let's Encrypt (auto-renew) |

### 1.3 System Topology

```
                         ┌────────────────────────────────┐
                         │      hoaph.site                │
                         │  Marketing + SaaS Auth Layer   │
                         │  index.html + js/saas_app.js   │
                         │  js/saas_wizard.js             │
                         └──────────┬─────────────────────┘
                                    │
               ┌────────────────────┼────────────────────┐
               ▼                    ▼                    ▼
    ┌───────────────────┐ ┌─────────────────┐ ┌──────────────────────┐
    │   SaaS API Layer  │ │  Admin Panel    │ │  Tenant Instances    │
    │   php/api.php     │ │  admin/php/     │ │  {slug}.hoaph.site   │
    │   php/modules/    │ │  admin/js/      │ │  app/php/api.php     │
    │   saas/php/       │ │                 │ │  app/php/modules/    │
    └────────┬──────────┘ └────────┬────────┘ └──────────┬───────────┘
             │                     │                     │
             ▼                     ▼                     ▼
    ┌───────────────────┐ ┌─────────────────┐ ┌──────────────────────┐
    │  hoaph_saas_db    │ │  hoaph_saas_db  │ │  hoaph_{slug}_db     │
    │  (12 tables)      │ │  (shared)       │ │  (35+ tables each)   │
    └───────────────────┘ └─────────────────┘ └──────────────────────┘
```

### 1.4 Three-Portal System

| Portal | URL | Users | Purpose |
|--------|-----|-------|---------|
| **Officer Portal** | `{slug}.hoaph.site/app/` | superadmin, admin, auditor, cashier, inventory, staff | Full HOA management |
| **Homeowner Portal** | `{slug}.hoaph.site/portal/` | homeowners | View SOA, pay dues, submit concerns, book facilities |
| **Guard Portal** | `{slug}.hoaph.site/app/` (guard role) | guards | QR gate pass scanning, visitor logging |

---

## 2. Infrastructure & Deployment

### 2.1 Server Architecture

| Component | Detail |
|-----------|--------|
| **VPS IP** | 159.198.41.23 |
| **OS** | Ubuntu (Apache2 + MySQL + PHP 8.3) |
| **SSH** | Key-based (`~/.ssh/vps_key`) |
| **SSL** | Let's Encrypt, expires 2026-07-15 |

### 2.2 Domain Mapping

| Domain | VPS Path | Purpose |
|--------|----------|---------|
| `hoaph.site` | `/var/www/hoaph/` | Marketing + SaaS platform |
| `{slug}.hoaph.site` | `/var/www/hoaph-app/` | Tenant officer/portal/guard app |
| `nllbhoainc.site` | `/var/www/html/` | Production (La Belle HOA — separate fork) |

### 2.3 File System Layout

```
/var/www/hoaph/                      # SaaS codebase
├── index.html                       # Marketing + SaaS auth SPA
├── js/                              # SaaS JS (saas_app.js, saas_wizard.js, admin_tools.js)
├── php/                             # SaaS API layer
│   ├── api.php                      # Entry point (register, login, dashboard)
│   ├── config.php                   # Loads from /etc/hoaph-saas/config.php
│   ├── db.php                       # SaaS DB connection
│   ├── tenant_resolver.php          # Subdomain → tenant config
│   └── modules/
│       ├── saas_auth.php            # Registration, verification, provisioning
│       ├── saas_dashboard.php       # Dashboard data
│       └── saas_wizard.php          # Setup wizard
├── saas/php/modules/
│   ├── saas_account.php             # Account management
│   └── saas_billing.php             # Subscription + PayMongo
├── admin/                           # Platform admin panel
│   ├── index.html
│   ├── js/admin_app.js
│   └── php/
│       ├── api.php
│       └── modules/ (5 modules)
├── app/                             # Tenant application
│   ├── index.html                   # SPA shell
│   ├── css/                         # Stylesheets + tokens.css
│   ├── js/
│   │   ├── app.js                   # Main monolith (25K+ lines)
│   │   ├── ai_analysis.js
│   │   ├── new_features.js
│   │   ├── property_details_enhancements.js
│   │   ├── lookup_manager.js
│   │   ├── guard_accounts.js
│   │   ├── invoices.js
│   │   ├── concerns.js
│   │   └── modules/
│   │       ├── neighborhood_map.js
│   │       ├── construction_permits.js
│   │       ├── dhsud_reports.js
│   │       ├── gate_passes.js
│   │       ├── facility_calendar.js
│   │       └── maintenance_dashboard.js
│   └── php/
│       ├── api.php                  # Tenant API router (150+ actions)
│       ├── database.php             # DB connection + shared functions
│       ├── tenant_resolver.php      # Tenant config loader
│       ├── pdf_generators.php       # PDF rendering
│       ├── middleware/
│       │   ├── security_headers.php
│       │   ├── session_hardening.php
│       │   ├── auth_gate.php
│       │   └── csrf_guard.php
│       └── modules/ (46 files)
├── migrations/                      # Schema migrations + runner
│   ├── runner.php
│   ├── 001–010_*.sql
│   └── rollback_*.sql
└── tests/

/etc/hoaph-saas/                     # Config (outside webroot)
├── config.php                       # SaaS DB + PayMongo + SMTP credentials
└── tenants/
    └── hoaph_{slug}.php             # Per-tenant DB credentials

/var/www/hoaph-data/{slug}/uploads/  # Tenant file uploads (outside webroot)
```

### 2.4 Deployment Commands

```powershell
# SSH into VPS
ssh -i ~/.ssh/vps_key root@159.198.41.23

# Deploy file to SaaS platform
scp -i ~/.ssh/vps_key <local-file> root@159.198.41.23:/var/www/hoaph/<path>

# Deploy tenant app
scp -i ~/.ssh/vps_key <local-file> root@159.198.41.23:/var/www/hoaph-app/<path>

# Run remote script
scp -i ~/.ssh/vps_key script.sh root@159.198.41.23:/tmp/script.sh
ssh -i ~/.ssh/vps_key root@159.198.41.23 "bash /tmp/script.sh; rm /tmp/script.sh"

# Reload Apache
ssh -i ~/.ssh/vps_key root@159.198.41.23 "apache2ctl configtest && systemctl reload apache2"
```

### 2.5 Migration System

**Migration Runner**: `migrations/runner.php`

```bash
php migrations/runner.php status --all-tenants     # View migration status
php migrations/runner.php up --all-tenants         # Apply pending to all tenants
php migrations/runner.php up --saas                # SaaS database only
php migrations/runner.php up --tenant=slug         # Single tenant
php migrations/runner.php down rollback_file.sql   # Rollback specific migration
```

**Migration tracking table** (`schema_migrations`) exists in every database:
```sql
CREATE TABLE schema_migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    migration VARCHAR(255) NOT NULL UNIQUE,
    applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    checksum CHAR(64) NOT NULL  -- SHA-256 of migration file
);
```

**Naming convention**: `{NNN}_{description}.sql` with matching `rollback_{NNN}_{description}.sql`

**Safety rules**:
- Migrations must be idempotent (`IF NOT EXISTS`, `IF EXISTS`)
- Every forward migration has a rollback
- Run against demo first
- Large `ALTER TABLE`: use `pt-online-schema-change` for tables > 1M rows

---

## 3. Multi-Tenant Architecture

### 3.1 Isolation Model

**Database-per-tenant** isolation. Each HOA gets:
- Its own MySQL database (`hoaph_{slug}_db`)
- Its own MySQL user (random 32-char hex password)
- Its own config file at `/etc/hoaph-saas/tenants/hoaph_{slug}.php`
- Its own uploads directory at `/var/www/hoaph-data/{slug}/uploads/`
- A subdomain: `{slug}.hoaph.site`

### 3.2 Tenant Resolution Flow

```
1. Request arrives at {slug}.hoaph.site
       │
2. Apache wildcard vhost routes to /var/www/hoaph/
       │
3. tenant_resolver.php extracts slug from HTTP_HOST
       │
4. Validates slug: lowercase alphanumeric + hyphens only
       │
5. Loads config from /etc/hoaph-saas/tenants/hoaph_{slug}.php
       │
6. Sets constants: TENANT_SLUG, TENANT_UPLOADS_DIR
       │
7. Returns config array with isolated DB credentials
       │
8. If slug not found:
   ├── API request → HTTP 410 Gone
   └── Browser request → 302 redirect to hoaph.site
```

### 3.3 Provisioning Process

Triggered when email verification succeeds (`handle_saas_verify_email()`):

```
1. Create MySQL database: hoaph_{slug}_db
2. Create MySQL user with random password: bin2hex(random_bytes(16))
3. GRANT ALL PRIVILEGES on database to user
4. Import schema from /opt/hoaph-saas/provisioning/schema.sql
5. Create superadmin user in tenant DB (registrant's email)
6. Set initial settings:
   - company_name = HOA name
   - website_title = HOA name
   - hoa_contact_email = registrant's email
   - property_limit = plan-based (standard=150, professional=500, enterprise=unlimited)
7. Write tenant config file to /etc/hoaph-saas/tenants/hoaph_{slug}.php
8. Create uploads directory: /var/www/hoaph-data/{slug}/uploads/
9. Create trial subscription (14-day)
10. Mark tenant as 'active'
```

### 3.4 SaaS Plans & Limits

| Plan | Max Properties | Max Linked HOAs | Label |
|------|---------------|-----------------|-------|
| Standard | 100 | 0 | Starter |
| Professional | 300 | 0 | Professional |
| Enterprise | 1500 | 5 | Enterprise |

---

## 4. SaaS Platform Layer

### 4.1 SaaS Database: `hoaph_saas_db`

**12 tables total:**

#### saas_tenants
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| hoa_name | VARCHAR(200) | Display name |
| slug | VARCHAR(100) UNIQUE | URL identifier |
| plan | ENUM('trial','standard','professional','enterprise') | Current plan |
| status | ENUM('pending_verification','pending_provisioning','active','suspended','cancelled') | Lifecycle state |
| db_name | VARCHAR(100) | Provisioned database name |
| db_user | VARCHAR(100) | Database username |
| instance_url | VARCHAR(500) | Tenant's public URL |
| gateway_customer_id | VARCHAR(255) | PayMongo customer ID |
| wizard_completed | TINYINT(1) DEFAULT 0 | Setup wizard done? |
| trial_ends_at | DATETIME | Trial expiration |
| parent_tenant_id | INT NULL | Enterprise multi-HOA parent |
| is_child_hoa | TINYINT(1) DEFAULT 0 | Is child of enterprise tenant |
| created_at | DATETIME | |
| updated_at | DATETIME | |

#### saas_users
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | FK to saas_tenants |
| full_name | VARCHAR(200) | |
| email | VARCHAR(255) UNIQUE | |
| password_hash | VARCHAR(255) | bcrypt/argon2 |
| role | ENUM('owner','admin') | Tenant-level role |
| is_platform_admin | TINYINT(1) DEFAULT 0 | Platform superadmin flag |
| platform_admin_username | VARCHAR(50) UNIQUE NULL | Platform admin login |
| is_email_verified | TINYINT(1) DEFAULT 0 | |
| email_verified_at | DATETIME | |
| last_login_at | DATETIME | |

#### saas_subscriptions
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | FK to saas_tenants |
| plan | ENUM('standard','professional','enterprise') | |
| billing_cycle | ENUM('monthly','quarterly','annual') | |
| status | ENUM('trialing','active','past_due','cancelled','expired') | |
| amount | DECIMAL(12,2) | Per billing cycle |
| currency | CHAR(3) DEFAULT 'PHP' | |
| trial_ends_at | DATETIME | |
| current_period_start | DATETIME | |
| current_period_end | DATETIME | |
| payment_method_id | INT | FK to saas_payment_methods |
| max_linked_hoas | TINYINT DEFAULT 0 | Enterprise multi-HOA |

#### saas_invoices
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | |
| subscription_id | INT | |
| invoice_number | VARCHAR(50) UNIQUE | INV-{YYYY}-{NNNN} |
| amount | DECIMAL(12,2) | |
| status | ENUM('draft','pending','paid','overdue','cancelled','refunded') | |
| billing_period_start | DATE | |
| billing_period_end | DATE | |
| due_date | DATE | |
| paid_at | DATETIME | |
| gateway_invoice_id | VARCHAR(255) | PayMongo checkout ref |

#### saas_payments
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | |
| invoice_id | INT | |
| amount | DECIMAL(12,2) | |
| payment_method | ENUM('card','gcash','maya','grab_pay','bank_transfer','over_the_counter','manual') | |
| status | ENUM('pending','processing','paid','failed','refunded') | |
| gateway_payment_id | VARCHAR(255) | PayMongo payment intent |
| receipt_url | VARCHAR(1000) | |
| paid_at | DATETIME | |

#### saas_payment_methods
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | |
| type | ENUM('card','gcash','maya') | |
| label | VARCHAR(100) | "Visa ending 4242" |
| last4 | CHAR(4) | |
| brand | VARCHAR(20) | visa, mastercard |
| is_default | TINYINT(1) DEFAULT 0 | |
| is_locked | TINYINT(1) DEFAULT 0 | Cannot remove during active sub |
| gateway_method_id | VARCHAR(255) | PayMongo method ref |

#### saas_refunds
| Column | Type | Purpose |
|--------|------|---------|
| id | INT PK AI | |
| tenant_id | INT | |
| payment_id | INT | |
| invoice_id | INT | |
| amount | DECIMAL(12,2) | Prorated or full |
| original_amount | DECIMAL(12,2) | |
| days_used | INT DEFAULT 0 | |
| total_days | INT DEFAULT 0 | |
| reason | ENUM('requested_by_customer','duplicate','fraudulent','others') | |
| status | ENUM('pending','processing','succeeded','failed') | |
| gateway_refund_id | VARCHAR(255) | |

#### Other SaaS tables
- **saas_email_verifications** — Token hash (SHA-256), 24h expiry, one-time use
- **saas_login_attempts** — IP + email + timestamp for rate limiting
- **saas_password_resets** — Token hash, expiry, one-time use, 2-min cooldown
- **saas_webhook_events** — PayMongo event deduplication (event_id UNIQUE)
- **schema_migrations** — Migration tracking

### 4.2 SaaS Billing Formulas

#### Tiered Pricing
```
SAAS_PROPERTY_TIERS = {
    standard: [
        { min: 1,   max: 100,  price_per_property: 12.00 },
        { min: 101, max: 300,  price_per_property: 10.00 },
        { min: 301, max: 1500, price_per_property: 8.00  }
    ],
    professional: [...],  // Same tiers, different prices
    enterprise:   [...]
}
```

#### Billing Amount Calculation
```
Step 1: price_per_property = tier_lookup(plan, property_count)
        → Find tier where min ≤ property_count ≤ max
        → Return price_per_property for that tier

Step 2: months = {
            monthly:   1,
            quarterly: 3,
            annual:    12
        }

Step 3: gross_amount = property_count × price_per_property × months

Step 4: discount = gross_amount × BILLING_DISCOUNT[cycle]
        BILLING_DISCOUNTS = {
            monthly:   0.00,   // No discount
            quarterly: 0.10,   // 10% off
            annual:    0.20    // 20% off
        }

Step 5: final_amount = gross_amount - discount
```

#### Trial System
```
SAAS_TRIAL_DAYS = 14
SAAS_SETUP_GRACE_DAYS = 15

On registration:
    trial_ends_at = NOW() + 14 days

On first payment:
    trial_ends_at = trial_ends_at + 15 days (setup grace)

Access gate (tenant_resolver.php):
    IF wizard_completed = 0 → Block access (redirect to wizard)
    IF trial_ends_at < NOW() AND subscription.status ≠ 'active' → Block access
```

### 4.3 SaaS Setup Wizard (7 Steps)

| Step | Key | Settings Configured |
|------|-----|-------------------|
| 1 | identity | company_name, hoa_address, hoa_contact_email, hoa_contact_phone, tin_number, dhsud_registration_number, logo |
| 2 | billing | dues_billing_mode, pesos_per_sqm/flat_rate_amount, soa_cutoff_day, esoa_generation_mode, hoa_billing_start_month/year, delinquency_unpaid_months_threshold, reserve_fund_percentage |
| 3 | penalties | penalty_enabled, penalty_type, penalty_rate, penalty_grace_days, penalty_cap_pct, penalty_trigger_day, penalty_compounding, auto_calculate_late_fees, late_fee_percentage, late_fee_cap_days |
| 4 | reminders | overdue_reminder_enabled, overdue_reminder_day, overdue_reminder_frequency, enable_collection_tracking |
| 5 | email | smtp_host, smtp_port, smtp_secure, smtp_user, smtp_pass |
| 6 | modules | 46+ module_*_enabled toggles |
| 7 | review | Review all + launch |

**SMTP Presets**: Gmail, Outlook, Yahoo, Zoho, Custom

### 4.4 PayMongo Integration

```
Payment Flow:
1. Tenant selects plan + billing cycle on SaaS dashboard
2. Frontend calls calculate_billing_amount() → shows price
3. Tenant clicks "Subscribe" → creates PayMongo Checkout Session
4. Redirected to PayMongo hosted payment page
5. PayMongo processes card/GCash/Maya
6. Webhook: payment.paid → process_payment_success()
   a. Update saas_payments.status = 'paid'
   b. Update saas_invoices.status = 'paid'
   c. Update saas_subscriptions.status = 'active'
   d. Store payment method (card details) if new
   e. Lock payment method to subscription
   f. Extend current_period_end
7. Webhook deduplication: Check saas_webhook_events.event_id UNIQUE

PayMongo Credentials:
    Loaded from /etc/hoaph-saas/config.php
    Mode: test | live
    Keys: secret_key, public_key, webhook_secret
```

---

## 5. Tenant Application Layer

### 5.1 Request Lifecycle

```
HTTP Request → {slug}.hoaph.site/app/php/api.php?action=X
       │
       ├── 1. tenant_resolver.php → Load tenant config + DB credentials
       │
       ├── 2. middleware/security_headers.php → Set HSTS, CSP, X-Frame-Options, etc.
       │
       ├── 3. middleware/session_hardening.php → Secure cookies, SameSite, HttpOnly
       │
       ├── 4. middleware/auth_gate.php → Check session (skip for login/logout)
       │       IF no session → 401 Unauthorized
       │
       ├── 5. middleware/csrf_guard.php → Validate X-CSRF-Token (skip for GET)
       │       IF token mismatch → 403 Forbidden
       │
       ├── 6. action_permission_map → Check if user has required permission
       │       IF denied → 403 Permission Denied
       │
       ├── 7. Route to handler module → require_once "modules/{module}.php"
       │       Call handle_{action}($pdo, $data, $user_id, $role, $granted)
       │
       └── 8. JSON response → { status: 'success'|'error', data, message }
```

### 5.2 Module File Map (46 Handler Modules)

| Module File | Actions | Purpose |
|-------------|---------|---------|
| `dashboard.php` | 8 | Dashboard data, notifications, onboarding |
| `properties.php` | 13 | Property CRUD, vehicles, arrears preview, history |
| `owners.php` | 5 | Owner CRUD, linked properties/vehicles |
| `payments.php` | 8 | Payment CRUD, POS, reconciliation, receipts |
| `payment_proofs.php` | 3 | Payment proof management |
| `arrears.php` | 6 | Arrears CRUD, bulk generation |
| `calculations.php` | — | Shared: SOA, ledger, membership, balance, COA helpers |
| `billing_catalog.php` | — | Active dues product, membership product, bond fees |
| `delinquency.php` | 12 | Standing calculation, snapshots, PDF notices |
| `invoices.php` | 8 | Invoice CRUD, payment linking |
| `expenses.php` | 3 | Expense CRUD |
| `budget.php` | 3 | Budget CRUD |
| `refunds.php` | 4 | Bond refund processing |
| `bonds.php` | 6 | Bond type management, receipts, forfeiture |
| `products_services.php` | 4 | Product catalog CRUD |
| `discount_rules.php` | 5 | Discount rule management |
| `dues_matrix.php` | 1 | Dues matrix view |
| `accounting/chart_of_accounts.php` | 3 | COA CRUD |
| `accounting/journal_entries.php` | 6 | Journal entry CRUD, posting, reversal |
| `accounting/fund_transfers.php` | 2 | Fund transfer CRUD |
| `accounting/transactions.php` | 3 | Transaction history, account ledger, trial balance |
| `accounting/financial_reports.php` | 5 | P&L, balance sheet, cash flow, aging, daily expenses |
| `soa.php` | 5 | SOA PDF generation, bulk SOA, email delivery |
| `settings.php` | 10 | Settings CRUD, billing config, import, reminders |
| `users.php` | 12 | User CRUD, passwords, OTP, avatars |
| `auth.php` | — | Login, OTP, remember-me, session management |
| `announcements.php` | 4 | Announcement CRUD |
| `events.php` | 5 | Event CRUD, RSVPs, attendance |
| `violations.php` | 4 | Violation CRUD |
| `documents.php` | 3 | Document CRUD |
| `stickers.php` | 3 | Car sticker CRUD |
| `communications.php` | 8 | Messaging, notifications, preferences |
| `concerns.php` | 8 | Concern/ticket CRUD, comments, assignment |
| `tenant_management.php` | 3 | Occupant/tenant records |
| `tenants.php` | 3 | Tenant/renter management |
| `inventory.php` | 7 | Inventory CRUD, rentals |
| `bookings.php` | 10 | Booking CRUD, facilities, calendar, availability |
| `maintenance.php` | 12 | Maintenance CRUD, Kanban, SLA, timeline |
| `construction_permits.php` | 20 | Permit workflow, documents, workers, comments |
| `gate_passes.php` | 8 | QR gate pass CRUD, scanning |
| `dhsud_reports.php` | 8 | DHSUD compliance report generation |
| `collection.php` | 3 | Collection tracking logs |
| `fines.php` | 4 | Fine management |
| `transfers.php` | 3 | Property transfer tracking |
| `guard_accounts.php` | 4 | Guard account management, gate log |
| `reports.php` | 2 | General reports, audit log |
| `audit_center.php` | 11 | Audit dashboard, collections, expenses, budget variance |
| `letter_templates.php` | 9 | Letter templates, email sending |
| `backup.php` | 4 | Database backup, CSV export |
| `generic_data.php` | 12 | Generic data fetching, search, health report |
| `lookup.php` | 7 | Lookup value management |

**Total API Actions: ~280+**

---

## 6. Database Schema (Complete)

### 6.1 Tenant Database Tables (35+)

#### Core Tables

**properties**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
property_code VARCHAR(50) UNIQUE
block_number VARCHAR(50)
lot_number VARCHAR(50)
address TEXT
lot_area DECIMAL(12,2)               -- Square meters
model VARCHAR(100)
owner_id INT                          -- FK to owners
status VARCHAR(50)                    -- active, sold, vacant
consolidated_with_id INT NULL         -- FK to properties (owner consolidation)
is_pasalo TINYINT(1) DEFAULT 0        -- Transfer flag
assumed_by_name VARCHAR(200)          -- Pasalo buyer
buyers_acceptance_date DATE           -- When billing starts
membership_fee_paid TINYINT(1) DEFAULT 0
membership_fee_paid_date DATE
membership_fee_or_number VARCHAR(50)
developer_account TINYINT(1) DEFAULT 0
moved_in TINYINT(1) DEFAULT 0
moved_in_date DATE
created_at DATETIME
updated_at DATETIME

INDEX idx_prop_status (status)
INDEX idx_prop_consolidated (consolidated_with_id)
INDEX idx_prop_block_lot (block_number, lot_number)
```

**owners**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
first_name VARCHAR(100)
last_name VARCHAR(100)
email VARCHAR(255)
phone VARCHAR(20)
status VARCHAR(50) DEFAULT 'active'
created_at DATETIME
updated_at DATETIME
```

**users**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
username VARCHAR(100) UNIQUE
password_hash VARCHAR(255)            -- bcrypt
first_name VARCHAR(100)
last_name VARCHAR(100)
email VARCHAR(255)
phone VARCHAR(20)
role VARCHAR(50)                      -- superadmin, admin, auditor, cashier, inventory, staff, guard
status VARCHAR(50) DEFAULT 'active'
custom_permissions JSON NULL          -- Override role template
otp_enabled TINYINT(1) DEFAULT 0
otp_secret VARCHAR(255) NULL
login_attempts INT DEFAULT 0
locked_until DATETIME NULL
last_login_at DATETIME
force_password_change TINYINT(1) DEFAULT 0
avatar_path VARCHAR(500)
created_at DATETIME
updated_at DATETIME
```

**settings**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
setting_key VARCHAR(255) UNIQUE
setting_value LONGTEXT
setting_group VARCHAR(50) NULL
sync_status VARCHAR(20) NULL
last_synced_at DATETIME NULL
```

#### Billing Tables

**arrears**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
property_id INT NOT NULL              -- FK to properties
month INT NOT NULL                    -- 1-12
year INT NOT NULL
amount DECIMAL(12,2) DEFAULT 0
type VARCHAR(30) DEFAULT 'dues'       -- 'dues' or 'penalty'
status VARCHAR(20) DEFAULT 'unpaid'   -- unpaid|paid|partial|void|voided|cancelled|waived|writeoff
notes TEXT                            -- Pro-rating info, penalty notes
source_arrear_id INT NULL             -- FK to arrears (penalty linked to dues)
sync_status TINYINT DEFAULT 0
last_synced_at DATETIME
created_at DATETIME
updated_at DATETIME

UNIQUE KEY idx_arr_unique (property_id, month, year)
INDEX idx_arr_prop_status (property_id, status)
INDEX idx_arr_period (billing_period)
INDEX idx_arr_source (source_arrear_id)
```

**payments**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
property_id INT                       -- FK to properties
amount DECIMAL(12,2)
payment_date DATE
payment_type VARCHAR(50)              -- monthly_dues, membership_fee, bond, sticker, penalty, custom
payment_method VARCHAR(50)            -- cash, check, bank_transfer, gcash, maya
or_number VARCHAR(50)                 -- Official Receipt (for dues/membership/stickers)
ar_number VARCHAR(50)                 -- Accounts Receivable (for bonds)
billing_period VARCHAR(10)            -- e.g., "2026-04"
reference VARCHAR(100)
receipt_type VARCHAR(20)
notes TEXT
status VARCHAR(50) DEFAULT 'approved' -- pending, approved, voided
processed_by_user_id INT              -- FK to users
sync_status TINYINT DEFAULT 0
created_at DATETIME
updated_at DATETIME

INDEX idx_pay_date_prop (payment_date, property_id)
INDEX idx_pay_status (status)
INDEX idx_pay_period (billing_period)
```

**products_services** (Billing Catalog)
```sql
id INT PRIMARY KEY AUTO_INCREMENT
code VARCHAR(50) UNIQUE               -- MONTHLY_DUES, MEMBERSHIP_FEE, BOND_NR_INTERIOR, etc.
name VARCHAR(255)
description TEXT
category ENUM('dues','fee','bond','penalty','service','other')
pricing_type ENUM('per_sqm','fixed','variable')
unit_amount DECIMAL(12,2)
tax_inclusive TINYINT(1) DEFAULT 1
is_recurring TINYINT(1) DEFAULT 0
recurrence_interval VARCHAR(50)       -- monthly, quarterly, annual
gl_account VARCHAR(50)                -- COA account code
status VARCHAR(20)
sort_order INT DEFAULT 0
created_at DATETIME
updated_at DATETIME
```

#### Accounting Tables

**chart_of_accounts**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
code VARCHAR(20) UNIQUE               -- 1100, 2200, 4100, etc.
name VARCHAR(255)
account_type ENUM('asset','liability','equity','revenue','expense')
normal_balance ENUM('debit','credit')
parent_id INT NULL                    -- FK for hierarchy
opening_balance DECIMAL(14,2) DEFAULT 0
dhsud_category ENUM(...)             -- DHSUD report mapping
dhsud_line_item VARCHAR(120)
is_active TINYINT(1) DEFAULT 1
created_at DATETIME
updated_at DATETIME
```

**journal_entries**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
entry_no VARCHAR(20) UNIQUE           -- JE-{YYYY}-{NNNN}
entry_date DATE
description TEXT
entry_type VARCHAR(20)                -- manual, auto_payment, auto_expense, auto_refund
source_type VARCHAR(50)               -- payment, expense, refund, transfer
source_id INT
reference VARCHAR(100)
status VARCHAR(20)                    -- draft, posted, reversed
posted_by INT NULL                    -- FK to users
posted_at DATETIME
reversed_by_entry_id INT NULL
created_at DATETIME
updated_at DATETIME

INDEX idx_je_date (entry_date)
INDEX idx_je_status (status)
```

**journal_lines**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
journal_entry_id INT                  -- FK to journal_entries
account_id INT                        -- FK to chart_of_accounts
debit DECIMAL(14,2) DEFAULT 0
credit DECIMAL(14,2) DEFAULT 0
description VARCHAR(255)
```

#### Construction Tables

**construction_permits**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
permit_number VARCHAR(30) UNIQUE
property_id INT                       -- FK to properties
bond_type_code VARCHAR(20)
bond_amount DECIMAL(12,2) DEFAULT 0
project_description TEXT
contractor_name VARCHAR(150)
contractor_contact VARCHAR(100)
estimated_start_date DATE
estimated_end_date DATE
actual_start_date DATE
actual_end_date DATE
status VARCHAR(30) DEFAULT 'submitted'  -- Workflow state machine
rejection_reason TEXT
assigned_to INT                       -- FK to users
approved_by INT                       -- FK to users
approved_at DATETIME
inspected_by INT                      -- FK to users
signature_data MEDIUMTEXT             -- Digital signature blob
signer_title VARCHAR(100)
submitted_via VARCHAR(20) DEFAULT 'admin'
created_by INT
created_at DATETIME
updated_at DATETIME
```

**permit_workflow_steps** — State machine definition:
```
submitted → under_review, rejected
under_review → approved, rejected, revision_requested
revision_requested → under_review, rejected
approved → awaiting_payment
awaiting_payment → active
active → inspection, completed
inspection → completed, active
completed (terminal)
rejected (terminal)
```

**construction_documents**, **construction_comments**, **construction_workers** — Linked to permit via FK with CASCADE DELETE.

**bond_types**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
code VARCHAR(20) UNIQUE               -- interior, exterior, custom
display_name VARCHAR(100)
total_amount DECIMAL(12,2)
non_refundable_fee DECIMAL(12,2)
is_active TINYINT(1) DEFAULT 1
```

#### Community Tables

**gate_passes**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
pass_code VARCHAR(64) UNIQUE          -- bin2hex(random_bytes(32))
pass_type ENUM('visitor','delivery','contractor','move_in','move_out','other')
property_id INT NOT NULL
requested_by INT NOT NULL
approved_by INT NULL
visitor_name VARCHAR(200)
visitor_id_type ENUM('id_card','drivers_license','passport','other')
visitor_id_ref VARCHAR(100)           -- Last 4 digits only
vehicle_plate VARCHAR(20)
purpose TEXT
valid_from DATETIME
valid_until DATETIME
max_entries TINYINT DEFAULT 1         -- 0 = unlimited
entry_count INT DEFAULT 0
status ENUM('pending','approved','active','used','expired','revoked')
revoked_by INT NULL
revoked_reason TEXT
notes TEXT
```

**gate_pass_scans**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
gate_pass_id INT NOT NULL             -- FK CASCADE
scan_type ENUM('entry','exit')
scanned_by INT                        -- FK to users (guard)
scanned_at DATETIME
scan_location VARCHAR(100)            -- "Gate 1 — North"
scan_method ENUM('qr_scan','manual','api')
photo_path VARCHAR(500)
notes TEXT
```

**facilities**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
name VARCHAR(150)
description TEXT
capacity SMALLINT DEFAULT 0
hourly_rate DECIMAL(12,2) DEFAULT 0
half_day_rate DECIMAL(12,2) DEFAULT 0
full_day_rate DECIMAL(12,2) DEFAULT 0
deposit_amount DECIMAL(12,2) DEFAULT 0
min_advance_hours SMALLINT DEFAULT 24
operating_hours_from TIME
operating_hours_to TIME
color VARCHAR(7) DEFAULT '#10B981'
rules TEXT
is_active TINYINT(1) DEFAULT 1
```

**bookings** (extended)
```sql
-- Original columns + new columns from migration 008:
facility_id INT NULL                  -- FK to facilities
booking_type ENUM('hourly','half_day','full_day') DEFAULT 'full_day'
computed_fee DECIMAL(12,2) DEFAULT 0
deposit_paid DECIMAL(12,2) DEFAULT 0
deposit_refunded DECIMAL(12,2) DEFAULT 0
```

**maintenance_requests** (extended)
```sql
-- Original + new columns from migration 009:
priority ENUM('low','medium','high','urgent')
category ENUM('plumbing','electrical','structural','landscaping','pest_control',
              'road_repair','drainage','lighting','gate_barrier','common_area','other')
estimated_cost DECIMAL(12,2)
actual_cost DECIMAL(12,2)
assigned_to INT
due_date DATE
resolved_at DATETIME
satisfaction_rating TINYINT           -- 1-5
satisfaction_comment TEXT
is_recurring TINYINT(1) DEFAULT 0
recurrence_interval_days SMALLINT
parent_ticket_id INT
sla_hours SMALLINT
```

**maintenance_activities**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
request_id INT NOT NULL               -- FK CASCADE
activity_type ENUM('status_change','assignment','comment','cost_update',
                   'escalation','photo_upload','sla_breach','rating_submitted')
description TEXT
old_value VARCHAR(255)
new_value VARCHAR(255)
performed_by INT                      -- FK to users
photo_path VARCHAR(500)
created_at DATETIME
```

#### DHSUD Reporting Tables

**dhsud_reports**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
report_type ENUM('receipts_disbursements','balance_sheet','aging_receivables',
                 'budget_vs_actuals','annual_audit','quarterly_summary')
period_start DATE
period_end DATE
fiscal_year SMALLINT
fiscal_quarter TINYINT NULL           -- 1-4 for quarterly
status ENUM('draft','generated','reviewed','submitted','archived')
generated_by INT                      -- FK to users
reviewed_by INT NULL
submitted_at DATETIME NULL
file_path VARCHAR(500)                -- Generated PDF path
report_data JSON                      -- Point-in-time financial snapshot
notes TEXT
```

**receivables_aging_snapshots**
```sql
id INT PRIMARY KEY AUTO_INCREMENT
report_id INT NOT NULL                -- FK CASCADE
property_id INT NOT NULL
current_amount DECIMAL(12,2) DEFAULT 0    -- 0-30 days
days_31_60 DECIMAL(12,2) DEFAULT 0
days_61_90 DECIMAL(12,2) DEFAULT 0
days_91_120 DECIMAL(12,2) DEFAULT 0
days_120_plus DECIMAL(12,2) DEFAULT 0
total DECIMAL(12,2) DEFAULT 0
```

#### Other Tenant Tables

- **invoices** + **invoice_items** + **invoice_payments** — Invoice management
- **expenses** — Expense tracking
- **budget** — Budget management
- **refunds** — Bond refund tracking
- **violations** — Violation management
- **concerns** + **concern_comments** — Ticket/concern system
- **announcements** — Announcement management
- **events** + **event_rsvps** — Event management
- **documents** — Document storage
- **stickers** — Car sticker management
- **fines** — Fine management
- **inventory** + **rentals** — Inventory and equipment rental
- **transfers** — Property transfer tracking
- **communications** — Internal messaging
- **collection_logs** — Collection attempt tracking
- **tenants** — Occupant/renter records
- **audit_log** — Full audit trail
- **user_remember_tokens** — Remember-me persistence
- **user_sessions** — Officer portal sessions
- **letter_templates** — Reusable letter/email templates
- **property_history** — Property event log

---

## 7. Authentication & Security

### 7.1 SaaS Layer Authentication

```
Registration Flow:
1. User submits: hoa_name, full_name, email, password
2. Validate: email format, password ≥8 chars, unique email
3. Hash password: password_hash($password, PASSWORD_DEFAULT)
4. Generate verification token: bin2hex(random_bytes(32))
5. Store token hash: hash('sha256', $token)
6. Send verification email with link: hoaph.site/#verify?token={raw_token}
7. Token expires in 24 hours

Login Flow:
1. Validate credentials: password_verify($input, $stored_hash)
2. Rate limiting:
   - Max 20 attempts per IP in 15 minutes
   - Max 10 attempts per email in 15 minutes
3. Regenerate session ID: session_regenerate_id(true)
4. Set session: user_id, tenant_id, role, csrf_token
5. Return: user profile + CSRF token

Token Generation:
- Verification tokens: bin2hex(random_bytes(32))
- CSRF tokens: bin2hex(random_bytes(32))
- Session IDs: PHP default (regenerated on login)
- NEVER: rand(), mt_rand(), uniqid()
```

### 7.2 Tenant Layer Authentication

```
Officer Login:
1. POST /api.php?action=login → { username, password }
2. Validate credentials (password_verify)
3. Check account status (not locked, not suspended)
4. Check login_attempts < max (lockout after 5 failed)
5. If OTP enabled → return { status: 'otp_required' }
6. Session regeneration + hardening
7. Set session: user_id, role, custom_permissions, csrf_token
8. Auto-generate arrears if cutoff conditions met

Guard/Officer Portal Login:
1. Token-based auth (no PHP sessions)
2. Generate session_token: bin2hex(random_bytes(64))
3. Store in user_sessions table with expiry
4. Subsequent requests: X-Officer-Token header
5. Heartbeat endpoint keeps session alive
```

### 7.3 Security Headers (Centralized)

```php
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
// Plus HSTS, CSP via security_headers.php middleware
```

### 7.4 CSRF Protection

```
1. Token generated on login: bin2hex(random_bytes(32))
2. Stored in session AND returned to frontend
3. Frontend sends on every POST/PUT/DELETE: X-CSRF-Token header
4. Backend validates: hash_equals($session_token, $header_token)
5. Constant-time comparison prevents timing attacks
```

### 7.5 SQL Injection Prevention

```
ALL queries use PDO prepared statements with positional placeholders:
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
    $stmt->execute([$id]);

Dynamic IN clauses:
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM properties WHERE id IN ($placeholders)");

Dynamic ORDER BY: whitelisted column names only

FORBIDDEN:
    $pdo->query("SELECT * FROM t WHERE id = $id");
    $pdo->prepare("SELECT * FROM t WHERE name = '$name'");
```

### 7.6 Password Security

```
Hashing: password_hash($password, PASSWORD_DEFAULT)  // bcrypt
Verify:  password_verify($input, $stored_hash)

Password Requirements (SaaS):
    - Minimum 8 characters
    - Strength meter on frontend (UI only)

Account Lockout:
    - 5 failed attempts → locked for 15 minutes
    - Lockout tracked in login_attempts
```

### 7.7 File Upload Security

```
1. Randomize filenames: bin2hex(random_bytes(4)) . '.' . $ext
2. Whitelist extensions: jpg, jpeg, png, gif, pdf, doc, docx
3. Never trust client MIME type
4. Store outside webroot: /var/www/hoaph-data/{slug}/uploads/
5. Serve via PHP (not direct Apache access)
```

---

## 8. Permission System (RBAC)

### 8.1 Architecture

```
action_permission_map (in api.php):
    Maps every API action → required permission(s)
    Example: 'save_payment' → 'payments_edit'
             'process_payment' → ['payments_edit', 'pos']

Authorization Check:
    hasPermissionWithRoleFallback(required_key, custom_permissions, role)
    1. If custom_permissions exists → check against it
    2. Otherwise → check against getServerRoleTemplate(role)
    3. Supports array of keys (any-of matching)
```

### 8.2 Role Templates (60+ Permissions)

| Role | Access Level |
|------|-------------|
| **superadmin** | ALL permissions (200+) |
| **admin** | Most permissions except platform admin, some settings |
| **auditor** | Read-only: reports, audit trails, budget, payments, expenses, accounting |
| **cashier** | POS, payments, stickers, collection tracking, profile |
| **inventory** | Inventory, rentals, maintenance, equipment, bookings |
| **staff** | Dashboard, properties, owners, tenants, bookings, maintenance, basic operations |
| **guard** | Gate log, QR scanning, visitor management |

### 8.3 Custom Permissions

Per-user permission overrides stored in `users.custom_permissions` (JSON array):
```json
["dashboard", "properties", "payments_edit", "payments_delete", "pos", "reports"]
```

When present, custom_permissions **replace** the role template entirely — explicit grants only.

### 8.4 Module Gating

Each module can be enabled/disabled via settings:
```
module_bookings_enabled = '1'|'0'
module_events_enabled = '1'|'0'
module_communications_enabled = '1'|'0'
// ... 46+ module flags
```

Frontend checks: `App.isModuleEnabled(modulePath)` before rendering
Backend checks: Can be enforced in handler or via module config

### 8.5 Plan-Based Feature Gating

Some features are restricted by SaaS plan:
- Standard: Basic modules only
- Professional: All modules
- Enterprise: Multi-HOA linking, advanced reports

Frontend sidebar: `buildSidebarLinks()` checks plan for feature visibility

---

## 9. Billing & Financial Engine

### 9.1 Billing Modes

| Mode | Setting | Formula |
|------|---------|---------|
| **Per Square Meter** | `dues_billing_mode = 'per_sqm'` | `monthly_dues = lot_area × pesos_per_sqm` |
| **Flat Rate** | `dues_billing_mode = 'flat_rate'` | `monthly_dues = flat_rate_amount` |

### 9.2 Products & Services Catalog (Billing Source)

The billing catalog (`products_services` table) is the authoritative source for billing rates. Fallback chain:

```
For Monthly Dues:
    1. Active product WHERE code='MONTHLY_DUES' AND category='dues' AND is_recurring=1
    2. Legacy settings: dues_billing_mode + pesos_per_sqm / flat_rate_amount
    3. RuntimeException if neither available

For Membership Fee:
    1. Active product WHERE code='MEMBERSHIP_FEE'
    2. Legacy setting: membership_fee_per_sqm
    3. Derived: 4 × dues_product.unit_amount

For Bond Non-Refundable Fees:
    1. Product WHERE code='BOND_NR_INTERIOR' or 'BOND_NR_EXTERIOR'
    2. bond_types table fallback
```

### 9.3 Monthly Arrears Generation

**Auto-generation** (`auto_generate_arrears_if_needed()`):
```
Trigger Conditions:
    current_day >= soa_cutoff_day (setting, default: 17)
    AND current_time >= soa_cutoff_time (setting, HH:MM)

Billing Month:
    month_before_cutoff = previous calendar month

Process:
    For each non-consolidated, billable property:
        IF buyers_acceptance_date > last_day_of_billing_month → SKIP
        IF arrear already exists for (property_id, month, year) → SKIP
        IF billing_month < hoa_billing_start (month/year) → SKIP

        Calculate amount:
            IF dues_billing_mode = 'per_sqm':
                amount = lot_area × pesos_per_sqm
            ELSE:
                amount = flat_rate_amount

        Pro-rating (if prorate_first_month = '1'):
            IF MONTH(acceptance_date) = billing_month
               AND YEAR(acceptance_date) = billing_year:
                remaining_days = days_in_month - DAY(acceptance_date) + 1
                amount = full_amount × (remaining_days / total_days_in_month)
                notes = "Pro-rated: {remaining_days}/{total_days} days"

        INSERT INTO arrears (property_id, month, year, amount, type='dues', status='unpaid')

    Check advance credit:
        IF property has negative balance (advance payment):
            Auto-apply payment to new arrear → mark as 'paid'
```

**Manual/selective generation** (`handle_generate_arrears_for_properties()`):
```
Input: property_ids[], month, year
Requires: superadmin role

For each property_id:
    SKIP if: consolidated secondary lot, no lot_area, no acceptance_date
    SKIP if: arrear already exists
    Calculate amount per billing mode
    INSERT arrear
```

### 9.4 Penalty System

**Auto-generation** (`auto_generate_penalties_if_needed()`):
```
Trigger: current_day = penalty_trigger_day (setting, default: 1)
Requires: penalty_enabled = '1'

For each unpaid dues arrear:
    IF days_since_due > penalty_grace_days (default: 30):

        IF penalty_type = 'percentage':
            IF penalty_compounding = 'simple':
                penalty_amount = original_dues_amount × (penalty_rate / 100)
            ELIF penalty_compounding = 'compound':
                penalty_amount = (original_dues + existing_unpaid_penalties) × (penalty_rate / 100)

        ELIF penalty_type = 'fixed':
            penalty_amount = penalty_rate  (flat amount)

        Capping (if penalty_cap_pct > 0):
            max_allowed = original_dues_amount × (penalty_cap_pct / 100)
            total_existing_penalties = SUM(existing penalty arrears for same source)
            remaining_cap = max_allowed - total_existing_penalties
            penalty_amount = MIN(penalty_amount, remaining_cap)
            IF remaining_cap ≤ 0 → SKIP (cap reached)

        INSERT INTO arrears (
            property_id, month, year, amount=penalty_amount,
            type='penalty', status='unpaid',
            source_arrear_id=original_dues_arrear_id,
            notes="Penalty on {month}/{year} dues"
        )
```

### 9.5 Membership Fee Calculation

```
Function: get_membership_fee_details($pdo, $property)

required = lot_area × membership_fee_per_sqm
    (fallback: lot_area × 4 × pesos_per_sqm)

paid = SUM(payments.amount WHERE payment_type='membership_fee' AND property_id=X)

balance = MAX(0, required - paid)

remaining = balance  (alias)

Returns: { required, paid, balance, remaining }
```

### 9.6 Statement of Account (SOA)

**Function**: `get_soa_data_for_property($pdo, $property_id)`

```
Step 1: Determine Billing Period
    cutoff_day = get_setting('soa_cutoff_day')  // default: 17
    IF current_day < cutoff_day:
        billing_month = current_month - 2
    ELSE:
        billing_month = current_month - 1

Step 2: Payment Window
    window_start = billing_period_start + cutoff_day
    window_end = next_period_start + cutoff_day - 1

Step 3: Calculate Amounts (all using bcmath)
    current_bill = SUM(arrears WHERE month=billing_month AND year=billing_year)

    previous_balance = SUM(all charges before period)
                     - SUM(all payments before payment_window)

    less_payment = SUM(payments WHERE date BETWEEN window_start AND window_end)

    total_due = previous_balance + current_bill - less_payment

Step 4: Due Date
    due_date = last_day_of_month(billing_month + 1)

Returns: {
    property, owner,
    billing_period: "YYYY-MM",
    current_bill, previous_balance, less_payment, total_due,
    payment_window: { start, end },
    due_date,
    arrears_detail: [...],
    payments_detail: [...]
}
```

### 9.7 Outstanding Balance Calculation

```
Function: calculate_outstanding_balance($pdo, $property_id)

total_charges = SUM(arrears.amount WHERE status NOT IN ('voided','cancelled','waived','writeoff'))
total_payments = SUM(payments.amount WHERE payment_type='monthly_dues' AND status='approved')

outstanding = bcsub(total_charges, total_payments, 2)

Returns: string (bcmath precision)
```

---

## 10. Payment Processing

### 10.1 Payment Types

| Type | Receipt | Rates |
|------|---------|-------|
| Monthly Dues | OR (Official Receipt) | Per billing mode |
| Membership Fee | OR | lot_area × membership_fee_per_sqm |
| Construction Bond (Interior) | AR (Accounts Receivable) | ₱10,000 (or bond_types table) |
| Construction Bond (Exterior) | AR | ₱20,000 (or bond_types table) |
| Car Sticker (4-wheel) | OR | ₱200 |
| Car Sticker (2/3-wheel) | OR | ₱150 |
| Penalty | OR | Per penalty settings |
| Custom | OR | Variable |

### 10.2 FIFO Payment Application (Ledger Engine)

**Function**: `build_arrears_ledger($arrears, $payments)`

```
Step 1: Filter arrears
    Exclude: voided, cancelled, waived, writeoff statuses
    Sort: oldest first (year ASC, month ASC)

Step 2: Pool payment credit
    credit = SUM(payments WHERE payment_type='monthly_dues')

Step 3: Apply FIFO
    FOR EACH arrear (oldest first):
        // Pay linked penalties first
        FOR EACH penalty WHERE source_arrear_id = arrear.id (oldest first):
            IF credit > 0:
                IF credit >= penalty.amount:
                    credit -= penalty.amount
                    penalty.remaining_balance = 0
                    penalty.status = 'paid'
                ELSE:
                    penalty.remaining_balance = penalty.amount - credit
                    penalty.status = 'partial'
                    credit = 0

        // Then pay the dues arrear
        IF credit > 0:
            IF credit >= arrear.amount:
                credit -= arrear.amount
                arrear.remaining_balance = 0
                arrear.status = 'paid'
            ELSE:
                arrear.remaining_balance = arrear.amount - credit
                arrear.status = 'partial'
                credit = 0
        ELSE:
            arrear.remaining_balance = arrear.amount
            arrear.status = 'unpaid'

Step 4: Return ledger
    [{ month, year, amount, remaining_balance, status, type, source_arrear_id }, ...]
```

### 10.3 process_payment() Flow

```
Input: property_id, amount, payment_method, or_number, ar_number, payment_date,
       bond_types[], sticker_types[], include_membership, notes

Process (within DB transaction):

1. VALIDATE
   - property_id exists
   - amount > 0
   - receipt numbers provided (OR for dues/membership/stickers, AR for bonds)

2. PROCESS BONDS (if bond_types present)
   FOR EACH bond_type:
       bond_amount = bond_types_table.total_amount
       IF exterior AND interior already paid:
           bond_amount = exterior_amount - interior_amount  // Upgrade differential

       INSERT payment (type='bond', receipt_type='AR', ar_number)
       remaining_amount -= bond_amount

3. PROCESS STICKERS (if sticker_types present)
   FOR EACH sticker:
       IF type = '4_wheel': sticker_amount = 200
       IF type = '2_3_wheel': sticker_amount = 150

       INSERT payment (type='sticker', receipt_type='OR', or_number)
       remaining_amount -= sticker_amount

4. PROCESS MEMBERSHIP FEE (if include_membership)
   fee = lot_area × membership_fee_per_sqm
   INSERT payment (type='membership_fee', receipt_type='OR', or_number)
   UPDATE property: membership_fee_paid=1, membership_fee_paid_date, membership_fee_or_number
   remaining_amount -= fee

5. PROCESS MONTHLY DUES (remaining amount)
   IF remaining_amount > 0:
       INSERT payment (type='monthly_dues', receipt_type='OR', or_number)

       // FIFO arrear application
       unpaid_arrears = SELECT arrears WHERE property_id=X AND status='unpaid'
                        ORDER BY year ASC, month ASC
       credit = remaining_amount

       FOR EACH arrear:
           // Pay linked penalties first
           penalties = SELECT arrears WHERE source_arrear_id=arrear.id AND status='unpaid'
           FOR EACH penalty:
               IF credit >= penalty.amount:
                   UPDATE penalty SET status='paid'
                   credit -= penalty.amount
               ELSE:
                   UPDATE penalty SET amount = amount - credit  (partial)
                   credit = 0
                   BREAK

           // Then pay dues
           IF credit >= arrear.amount:
               UPDATE arrear SET status='paid'
               credit -= arrear.amount
           ELSE:
               UPDATE arrear SET amount = amount - credit  (partial)
               credit = 0
               BREAK

6. LOG
   log_property_event() for each payment type
   log_action() for audit trail

7. COMMIT TRANSACTION

8. POST-COMMIT (deferred, non-transactional):
   - Create auto journal entries
   - Run post-payment automation
   - Queue payment confirmation email
```

### 10.4 Bond Refund Processing

```
Function: handle_process_refund()

Calculation:
    refundable = bond_amount - non_refundable_fee - total_refunded - total_forfeited

Process:
    1. Validate refundable > 0
    2. INSERT INTO refunds (payment_id, property_id, amount, reason, type='refund')
    3. Create auto journal entry:
       Debit: Bond Liability (2200)
       Credit: Cash (1100 or 1200)
       Reference: "REF-{refund_id}"

Forfeiture (handle_forfeit_bond):
    1. INSERT INTO refunds (type='forfeiture', amount=remaining)
    2. Create auto journal entry:
       Debit: Bonds Payable (2200)
       Credit: Other Revenue (4900)
```

---

## 11. Accounting Engine

### 11.1 Chart of Accounts (COA) Structure

| Code Range | Type | Examples |
|-----------|------|---------|
| 1000-1999 | Asset | 1100 Cash on Hand, 1200 Cash in Bank, 1300 Accounts Receivable |
| 2000-2999 | Liability | 2100 Accounts Payable, 2200 Bonds Payable |
| 3000-3999 | Equity | 3100 Retained Earnings, 3200 Reserve Fund |
| 4000-4999 | Revenue | 4100 Association Dues, 4200 Penalties/Interest, 4300 Membership Fees, 4500 Other Income, 4900 Bond Forfeiture |
| 5000-5999 | Expense | 5100 Salaries, 5200 Utilities, 5300 Maintenance, 5900 Other Expenses |

### 11.2 Auto Journal Entry System

Journal entries are created automatically for financial transactions:

**On Payment**:
```
Debit:  Cash account (1100 if cash, 1200 otherwise)
Credit: Revenue account per payment type:
    monthly_dues   → 4100 (Association Dues)
    penalty        → 4200 (Penalties/Interest)
    membership_fee → 4300 (Membership Fees)
    bond           → 2200 (Bonds Payable — liability, not revenue)
    sticker        → 4500 (Other Income)
    other          → 4500 (Other Income)

Entry: JE-{YYYY}-{NNNN}
Description: "Payment received: {type} - Blk {X} Lot {Y} (OR#/AR# {number})"
```

**On Expense**:
```
Debit:  Expense account (lookup by category, fallback 5900)
Credit: Cash account (1100)

Description: "Expense: {category} - {description}"
```

**On Refund**:
```
Debit:  Bond Liability (2200)
Credit: Cash (1100 or 1200)

Description: "Bond refund: {bond_type} - Blk {X} Lot {Y}"
```

**On Reversal**:
```
Create new JE with swapped debit↔credit lines
Mark original as 'reversed'
```

### 11.3 Auto-JE Validation Rules

```
1. All account_id values must exist in chart_of_accounts
2. SUM(debits) must equal SUM(credits) — verified with bcmath
3. Total must be non-zero
4. Skips entirely if module_chart_of_accounts_enabled ≠ '1'
```

### 11.4 Journal Entry Number Generation

```
Function: generate_journal_entry_no($pdo)

Format: JE-{YYYY}-{NNNN}
    YYYY = current year
    NNNN = sequential counter (zero-padded to 4 digits)
    Counter: MAX(entry_no sequence) for current year + 1
```

### 11.5 Account Balance Computation

```
Function: compute_account_balance_for_range($pdo, $account_id, $normal_balance, $opening, $date_from, $date_to)

IF normal_balance = 'debit':
    balance = opening + SUM(debits) - SUM(credits)  // in date range
ELIF normal_balance = 'credit':
    balance = opening + SUM(credits) - SUM(debits)  // in date range

All arithmetic uses bcmath with scale 2.
```

### 11.6 Financial Reports

| Report | Data Source | Computation |
|--------|------------|-------------|
| **Profit & Loss** | Journal lines (revenue - expenses) grouped by account | Revenue (4xxx) - Expenses (5xxx) = Net Income |
| **Balance Sheet** | Account balances as-of date | Assets = Liabilities + Equity |
| **Cash Flow** | Payments (operating receipts), Expenses (operating disbursements) | Operating + Investing + Financing = Net Cash |
| **AR Aging** | Arrears table, days since billing period | Buckets: Current, 31-60, 61-90, 91-120, 120+ |
| **Daily Expenses** | Expenses grouped by date | Sum per day with category breakdown |
| **Budget Variance** | Budget table vs actual expenses | Variance = Budgeted - Actual, % = (Actual/Budgeted) × 100 |

---

## 12. Delinquency & Standing

### 12.1 Standing Calculation

**Canonical function**: `calculate_standing_as_of($pdo, $as_of_date)`

```
For EACH non-consolidated, active property:

    1. Count unpaid months:
       unpaid_months = COUNT(arrears WHERE
           property_id = X
           AND type = 'dues'
           AND status NOT IN ('paid', 'voided', 'waived', 'writeoff')
           AND (year < as_of_year OR (year = as_of_year AND month <= as_of_month))
       )

    2. Sum total arrears:
       total_arrears = SUM(arrears.amount WHERE same conditions)

    3. Get threshold:
       threshold = get_setting('delinquency_unpaid_months_threshold')  // default: 2

    4. Determine standing:
       IF unpaid_months >= threshold:
           standing = 'delinquent'
       ELIF total_arrears <= 0 AND has_advance_credit:
           standing = 'credit'
       ELIF unpaid_months > 0:
           standing = 'on_terms'
       ELSE:
           standing = 'good_standing'

Returns per property:
    { property_id, block, lot, owner_name, unpaid_months, total_arrears, standing }
```

### 12.2 Standing States

| State | Condition | Color |
|-------|-----------|-------|
| **good_standing** | unpaid_months = 0 | Green |
| **on_terms** | 0 < unpaid_months < threshold | Yellow |
| **delinquent** | unpaid_months ≥ threshold | Red |
| **credit** | Advance payment (negative balance) | Blue |

### 12.3 Delinquency Notifications

```
Automated (cron-based):
    1. Calculate standing for all properties
    2. Filter delinquent properties
    3. Generate delinquent letters (PDF)
    4. Send via email (if SMTP configured)

Manual:
    1. Admin views delinquency dashboard
    2. Selects properties for notification
    3. Chooses letter template
    4. Generates PDF (individual or bulk)
    5. Sends email or prints

Letter Templates support merge fields:
    {{owner_name}}, {{block}}, {{lot}}, {{balance}},
    {{unpaid_months}}, {{current_date}}, {{hoa_name}}
```

---

## 13. Construction Permits & Bonds

### 13.1 Permit Workflow (State Machine)

```
    submitted
        │
        ▼
    under_review ───────► rejected (terminal)
        │    ▲
        │    │
        ▼    │
    revision_requested
        │
        ▼
    approved
        │
        ▼
    awaiting_payment ──── (bond payment recorded)
        │
        ▼
    active
        │
        ▼
    inspection
        │    │
        │    ▼
        │   active (re-inspect)
        │
        ▼
    completed (terminal)
```

### 13.2 Bond Types

| Code | Name | Amount | Non-Refundable Fee |
|------|------|--------|-------------------|
| interior | Interior Bond | ₱10,000 | Configurable |
| exterior | Exterior Bond | ₱20,000 | Configurable |
| custom | Custom Bond | Variable | Variable |

### 13.3 Bond Upgrade Logic

```
IF homeowner selects exterior bond AND interior bond already paid:
    charge = exterior_amount - interior_amount  // Differential only
```

### 13.4 Bond Refund Formula

```
refundable = bond_total_amount - non_refundable_fee - total_already_refunded - total_forfeited

IF refundable > 0:
    Process refund (creates JE: DR Bonds Payable, CR Cash)
ELSE:
    No refund available
```

---

## 14. Community Modules

### 14.1 Announcements
- CRUD with rich-text body (TinyMCE)
- Pin/unpin functionality
- Email broadcast to all owners

### 14.2 Events
- CRUD with date, time, location
- RSVP tracking
- Attendance sheet generation (PDF)

### 14.3 Violations
- Track violations per property
- Fine amounts
- Status lifecycle: open → resolved

### 14.4 Concerns/Tickets
- Ticket system for homeowner complaints
- Assignment to staff
- Comment thread
- Status: open → in_progress → resolved → closed

### 14.5 Communications
- Internal messaging between officers and homeowners
- Thread-based conversations
- Read/unread status
- Notification preferences per user

### 14.6 Car Stickers
- Vehicle registration per property
- Sticker issuance tracking
- QR code generation for stickers

### 14.7 Collection Tracking
- Log collection attempts (door-to-door)
- Track: date, collector, outcome, notes
- Links to delinquent properties

### 14.8 Property Transfers
- Track property sales/transfers
- From/to owner records
- Transfer date and documentation

---

## 15. QR Gate Pass System

### 15.1 Pass Types

| Type | Label | Icon | Color |
|------|-------|------|-------|
| visitor | Visitor | bi-person | primary |
| delivery | Delivery | bi-box-seam | info |
| contractor | Contractor | bi-wrench | warning |
| move_in | Move In | bi-truck | success |
| move_out | Move Out | bi-box-arrow-right | danger |
| other | Other | bi-three-dots | secondary |

### 15.2 Pass Lifecycle

```
pending → approved → active → used → (expired)
                         │
                         └→ revoked (manual cancel)
```

### 15.3 QR Generation & Scanning

```
QR Payload:
    pass_code = bin2hex(random_bytes(32))  // 64-char hex string
    URL: https://{slug}.hoaph.site/gate?code={pass_code}

Guard Scanner Flow:
    1. Guard opens scanner page (camera or manual entry)
    2. Scan QR → extract pass_code
    3. API: scan_gate_pass(pass_code, scan_type='entry'|'exit')
    4. Backend validates:
       - pass_code exists in gate_passes
       - status = 'active' or 'approved'
       - valid_from ≤ NOW() ≤ valid_until
       - entry_count < max_entries (or max_entries = 0 for unlimited)
    5. IF valid:
       - INSERT gate_pass_scans (scan record)
       - INCREMENT entry_count
       - IF entry_count >= max_entries: UPDATE status = 'used'
       - Return: ✅ APPROVED + visitor details + property info
    6. IF invalid:
       - Return: ❌ DENIED + reason (expired, revoked, over limit)

Security:
    - pass_code is cryptographically random (not sequential, not guessable)
    - QR validation requires active guard session
    - Visitor ID stored as last-4-digits only (PII minimization)
    - Rate limit: max 10 passes per property per day (configurable)
```

### 15.4 Settings

| Key | Default | Purpose |
|-----|---------|---------|
| gate_pass_auto_approve_types | 'visitor' | Pass types that skip approval |
| gate_pass_advance_hours | '24' | Min hours before valid_from |

---

## 16. Facility Booking & Calendar

### 16.1 Fee Calculation

```
Using bcmath for all amounts:

Hourly:
    fee = bcmul(hourly_rate, hours, 2)

Half-day:
    fee = half_day_rate  (flat)

Full-day:
    fee = full_day_rate  (flat)

Multi-day:
    fee = bcmul(full_day_rate, days, 2)

Deposit:
    deposit = deposit_amount  (separate from fee)
```

### 16.2 Availability Check

```sql
-- Conflict detection: overlapping bookings for same facility
SELECT id FROM bookings
WHERE facility_id = ?
  AND status IN ('approved', 'pending')
  AND start_date <= ? AND end_date >= ?
  AND (start_time IS NULL OR (start_time < ? AND end_time > ?))
LIMIT 1;

-- Blocked dates check
SELECT id FROM facility_blocked_dates
WHERE facility_id = ?
  AND blocked_date BETWEEN ? AND ?
LIMIT 1;

IF either returns a row → CONFLICT (cannot book)
```

### 16.3 Booking Lifecycle

```
pending → approved → (used) → completed
            │
            └→ cancelled (with reason)
```

---

## 17. Maintenance Ticketing & SLA

### 17.1 Kanban Board

| Column | Status | Description |
|--------|--------|-------------|
| Open | `open` | New requests awaiting assignment |
| In Progress | `in_progress` | Assigned and being worked on |
| On Hold | `on_hold` | Temporarily paused |
| Resolved | `resolved` | Work completed, pending closure |
| Closed | `closed` | Fully closed |

### 17.2 Priority Levels

| Priority | Label | Color | Default SLA (hours) |
|----------|-------|-------|-------------------|
| low | Low | info | 168 (7 days) |
| medium | Medium | warning | 72 (3 days) |
| high | High | danger | 24 (1 day) |
| urgent/critical | Critical | dark | 4 (4 hours) |

### 17.3 SLA Engine

```
SLA Settings (per tenant):
    maintenance_sla_emergency_hours = 4
    maintenance_sla_urgent_hours = 24
    maintenance_sla_normal_hours = 72
    maintenance_sla_low_hours = 168

SLA Calculation:
    due_date = created_at + sla_hours_for_priority

SLA Check (runs every 15 minutes via cron):
    FOR EACH active ticket:
        IF NOW() > due_date AND status NOT IN ('resolved', 'closed'):
            Auto-escalate priority: low → medium → high → urgent
            Log escalation activity
            Send notification to admin/assignee

SLA Metrics:
    compliance_pct = (resolved_within_sla / total_resolved) × 100
    avg_resolution = AVG(resolved_at - created_at) in hours
    breach_count = COUNT(tickets WHERE resolved_at > due_date OR still_open_past_due)
```

### 17.4 Activity Timeline

Every action on a ticket creates a `maintenance_activities` record:
- `status_change` — Status transitions
- `assignment` — Assignee changes
- `comment` — User comments
- `cost_update` — Cost estimate/actual changes
- `escalation` — Priority escalation
- `photo_upload` — Before/after photos
- `sla_breach` — SLA deadline exceeded
- `rating_submitted` — Satisfaction rating (1-5 stars)

### 17.5 Satisfaction Rating

After resolution, the ticket creator can rate:
```
satisfaction_rating: 1-5 (star rating)
satisfaction_comment: Free text feedback
CSAT = AVG(satisfaction_rating) across all rated tickets
```

---

## 18. DHSUD Compliance Reports

### 18.1 Report Types

| Type | Description | Regulatory Basis |
|------|-------------|-----------------|
| Receipts & Disbursements | Income vs expenses for period | DHSUD AO 2020-003 |
| Balance Sheet | Assets, liabilities, equity as-of date | RA 9904 |
| Aging Receivables | Per-property aging buckets | DHSUD quarterly requirement |
| Budget vs Actuals | Planned vs actual spending | RA 9904 |
| Annual Audit | Full-year financial summary | RA 9904 |
| Quarterly Summary | Quarterly financial overview | DHSUD quarterly requirement |

### 18.2 COA → DHSUD Category Mapping

| DHSUD Category | Maps To |
|---------------|---------|
| association_dues | Account code 4100 |
| penalties_interest | Account code 4200 |
| facility_income | Account code 4400 |
| other_income | Account code 4500, 4900 |
| salaries_wages | Account code 5100 |
| utilities | Account code 5200 |
| maintenance_repairs | Account code 5300 |
| security | Account code 5400 |
| insurance | Account code 5500 |
| administrative | Account code 5600 |
| depreciation | Account code 5700 |
| other_expenses | Account code 5800, 5900 |
| capital_expenditure | Account code 5950 |

### 18.3 Aging Buckets Calculation

```
For EACH property:
    Fetch all unpaid arrears (status NOT IN paid/voided/waived/writeoff)

    For EACH arrear:
        days_overdue = DATEDIFF(report_date, last_day_of(arrear.year, arrear.month))

        IF days_overdue <= 30:
            current_amount += arrear.amount
        ELIF days_overdue <= 60:
            days_31_60 += arrear.amount
        ELIF days_overdue <= 90:
            days_61_90 += arrear.amount
        ELIF days_overdue <= 120:
            days_91_120 += arrear.amount
        ELSE:
            days_120_plus += arrear.amount

    total = current + days_31_60 + days_61_90 + days_91_120 + days_120_plus

    INSERT INTO receivables_aging_snapshots (report_id, property_id, ...)
```

### 18.4 Report Lifecycle

```
draft → generated → reviewed → submitted → archived

Permissions:
    Generate: superadmin, admin, auditor
    Review: auditor only
    Submit: superadmin, admin
```

---

## 19. Frontend Architecture

### 19.1 SPA Structure

The frontend is a hash-based Single Page Application (SPA):

```
URL: {slug}.hoaph.site/app/#/{page}/{id?}

Router (App.router()):
    1. Parse hash: #/{page}/{id}
    2. Check authentication (redirect to login if not)
    3. Check setup wizard gate (redirect if not completed)
    4. Check permission: App.hasAccess(page)
    5. Check module enabled: App.isModuleEnabled(page)
    6. Call render function: App.render{Page}Page(container, id)
```

### 19.2 App Singleton State

```javascript
App = {
    apiBaseUrl: 'php/api.php',
    user: { id, username, first_name, last_name, role, email, custom_permissions },
    settings: { /* all tenant settings */ },
    theme: 'light' | 'dark',

    // Per-module state objects with:
    //   allData, currentPage, rowsPerPage, sortBy, sortDir,
    //   filterText, visibleColumns, + module-specific filters
    propertiesState, ownersState, paymentsState, expensesState,
    budgetState, chartOfAccountsState, journalEntriesState,
    fundTransfersState, transactionHistoryState, financialReportsState,
    auditState, dashboardState, reportState, announcementsState,
    eventsState, violationsState, documentsState, stickersState,
    auditLogState, productsServicesState, discountRulesState,
    bookingState, invoicesState, gatePassState, dhsudReportsState,
    facilityState, maintenanceState, // ... and more

    emailQueue: { items, running, paused, minimized, label, stats },
    notificationsCache, notificationsPollInterval
}
```

### 19.3 API Client

```javascript
App.api(action, payload = {}, method = 'POST', showLoader = true, _retryCount = 0)

→ Fetch: php/api.php?action={action}
→ Headers: Content-Type: application/json, X-CSRF-Token: {token}
→ Body: JSON.stringify(payload)
→ Auto-retry: up to 2 attempts on network failure (with backoff)
→ Error handling: 401/403 → graceful logout banner
→ Returns: { status, data, message, code, redirect_to }
```

### 19.4 Layout Components

```
┌─────────────────────────────────────────────────────────┐
│ HEADER                                                   │
│ Logo | Global Search | Notifications | Theme | User Menu │
├──────────┬──────────────────────────────────────────────┤
│ SIDEBAR  │ MAIN CONTENT                                 │
│          │                                               │
│ Main     │ Breadcrumb: Dashboard > Properties > Detail   │
│ ├ Dashboard│                                             │
│ ├ Properties│ [Dynamic page content rendered here]       │
│ ├ Owners │                                               │
│          │                                               │
│ Financials│                                              │
│ ├ Payments│                                              │
│ ├ Expenses│                                              │
│ ├ Budget │                                               │
│          │                                               │
│ Accounting│                                              │
│ ├ COA    │                                               │
│ ├ Journal│                                               │
│ ├ Reports│                                               │
│          │                                               │
│ Community│                                               │
│ ├ Announcements│                                         │
│ ├ Events │                                               │
│ ├ Violations│                                            │
│          │                                               │
│ Assets   │                                               │
│ ├ Inventory│                                             │
│ ├ Bookings│                                              │
│ ├ Maintenance│                                           │
│ ├ Gate Passes│                                           │
│          │                                               │
│ Admin    │                                               │
│ ├ Users  │                                               │
│ ├ Settings│                                              │
│ ├ Backup │                                               │
├──────────┴──────────────────────────────────────────────┤
│ SESSION TIMEOUT WARNING (hidden until idle)              │
└─────────────────────────────────────────────────────────┘
```

### 19.5 Common UI Patterns

**Table Rendering**:
```
1. Filter data by text + module-specific filters
2. Sort by sortBy/sortDir
3. Paginate: slice (page-1)*rowsPerPage to page*rowsPerPage
4. Render table with action column
5. Pagination controls at bottom
```

**Modal Pattern**:
```javascript
App.renderModal({
    id: 'unique-id',
    title: 'Modal Title',
    body: '<form>...</form>',
    footer: '<button class="btn btn-primary">Save</button>',
    size: 'lg'  // sm, default, lg, xl
});
```

**Toast Notifications**: Bootstrap 5 toasts (success/warning/danger)

**Currency Formatting**: `App.formatCurrency(amount)` → `₱1,234.56`

**Charts**: Chart.js 4.4 — Line, Bar, Doughnut, Pie with theme-aware colors

### 19.6 Email Queue System

```
App.emailQueue = {
    items: [],           // { to, subject, template, data, status }
    running: false,
    paused: false,
    minimized: false,
    label: 'Sending SOAs...',
    stats: { sent: 0, failed: 0 }
}

Process:
    1. Admin triggers bulk email (SOA, delinquent notices, announcements)
    2. Emails queued into emailQueue.items
    3. Background processor sends one at a time
    4. Widget shows progress (minimizable)
    5. Failed emails can be retried
```

### 19.7 Notification Polling

```
Polls get_notifications every 30 seconds
Shows bell icon badge with unread count
Click opens notification panel with list
Mark all as read button
```

### 19.8 Idle Detection

```
15-minute idle timeout
Shows countdown warning at 2 minutes remaining
Auto-logout when timer expires
Resets on: mousemove, keypress, click, scroll
```

### 19.9 Theme System

```
Two themes: light, dark
Stored in localStorage
Applied via CSS custom properties (tokens.css)
Toggle: App.toggleTheme()
Smooth transition: background-color, color, border-color

Dark mode overrides semantic tokens only:
    --bg-primary: #0f172a (vs #ffffff)
    --text-primary: #f1f5f9 (vs #111827)
    etc.
```

---

## 20. Platform Admin Panel

### 20.1 Access

- URL: `hoaph.site/admin/`
- Auth: `platform_admin_username` + password (from `saas_users` where `is_platform_admin = 1`)
- Dark theme (always)

### 20.2 Features

| Page | Route | Purpose |
|------|-------|---------|
| Dashboard | `#dashboard` | Tenant stats, revenue, by-plan/status charts |
| Tenants | `#tenants` | Tenant list, detail view, provision/suspend/delete |
| Tenant Detail | `#tenant/{id}` | Full tenant info + subscription + invoices + DB credentials |
| File Browser | `#files` | Server file management |
| phpMyAdmin | `#phpmyadmin` | Database administration link |
| Change Password | `#change-password` | Self-service password change |

### 20.3 Dashboard Metrics

- Total Tenants (count)
- Active Tenants (count)
- New Tenants (30 days, count)
- Monthly Revenue (sum)
- By Plan (pie chart)
- By Status (pie chart)
- Recent Tenants (table)

### 20.4 Admin API Actions

| Action | Module | Purpose |
|--------|--------|---------|
| `login` | platform_auth.php | Admin login |
| `logout` | platform_auth.php | Admin logout |
| `check_officer_session` | platform_auth.php | Session validation |
| `forgot_password` | platform_password.php | Password reset request |
| `reset_password` | platform_password.php | Password reset with token |
| `change_password` | platform_password.php | Change current password |
| `get_tenants` | platform_tenants.php | List all tenants |
| `get_tenant_detail` | platform_tenants.php | Detailed tenant info |
| `get_dashboard_stats` | platform_stats.php | Platform statistics |
| `get_files` | platform_files.php | File listing |
| `delete_file` | platform_files.php | File deletion |

---

## 21. API Reference (Complete)

### 21.1 SaaS Platform API (`php/api.php`)

**Public (no auth)**:
| Action | Method | Input | Output |
|--------|--------|-------|--------|
| `register` | POST | hoa_name, full_name, email, password | status, message |
| `login` | POST | email, password | status, user, csrf_token |
| `verify_email` | POST | token | status, code |
| `resend_verification` | POST | email | status, message |
| `forgot_password` | POST | email | status (always success — anti-enumeration) |
| `reset_password` | POST | token, password | status, message |

**Protected (require session)**:
| Action | Method | Input | Output |
|--------|--------|-------|--------|
| `logout` | POST | — | status |
| `get_dashboard` | GET | — | user, tenant, subscription, invoices, stats |
| `get_wizard` | GET | — | wizard settings |
| `save_wizard` | POST | step, settings{} | status |
| `complete_wizard` | POST | — | status |
| `skip_wizard` | POST | — | status |
| `calculate_billing` | POST | plan, property_count, billing_cycle | amount |
| `create_checkout` | POST | plan, billing_cycle | checkout_url |
| `get_billing` | GET | — | subscription, invoices, payment_methods |
| `update_plan` | POST | plan, billing_cycle | status |
| `cancel_subscription` | POST | reason | status |

### 21.2 Tenant API (`app/php/api.php`) — 280+ Actions

**Authentication**:
- `login`, `verify_otp`, `logout`
- `check_officer_session`, `restore_officer_remember`
- `officer_login`, `officer_heartbeat`, `officer_logout`, `officer_change_password`

**Dashboard** (8 actions):
- `get_dashboard_data`, `get_notifications`, `get_overdue_summary`
- `get_billing_cron_status`, `get_reminder_history`
- `get_onboarding_progress`, `dismiss_onboarding`, `get_dashboard_widgets`

**Properties** (13 actions):
- `get_properties`, `get_property`, `add_property`, `save_property`
- `bulk_update_properties`, `get_property_vehicles`
- `preview_property_arrears`, `get_property_history`, `get_payment_behavior`
- `get_payment_terms`, `save_payment_term`, `delete_payment_term`
- `get_property_tenant`

**Owners** (5): `get_owners`, `save_owner`, `delete_owner`, `get_owner_properties`, `get_owner_vehicles`

**Payments** (8): `get_payments`, `save_payment`, `process_payment`, `delete_payment`, `reconcile_payments`, `bulk_update_payments`, `get_payment_reconciliation_status`, `get_payment_receipt`

**Payment Proofs** (3): `get_payment_proofs`, `update_payment_proof`, `delete_payment_proof`

**Arrears** (6): `get_arrears`, `save_arrear`, `delete_arrear`, `mark_arrear_paid`, `mark_arrear_unpaid`, `generate_arrears_for_properties`

**Expenses** (3): `get_expenses`, `save_expense`, `void_expense`

**Budget** (3): `get_budgets`, `save_budget`, `delete_budget`

**Invoices** (8): `get_invoices`, `get_invoice_detail`, `get_invoice_summary`, `save_invoice`, `delete_invoice`, `update_invoice_status`, `apply_payment_to_invoice`, `remove_payment_from_invoice`

**Refunds** (4): `get_all_refunds`, `get_refund_data`, `process_refund`, `update_refund`

**Bonds** (6): `list_bond_types`, `save_bond_type`, `delete_bond_type`, `toggle_bond_type_status`, `get_bond_receipt`, `forfeit_bond`

**Products & Services** (4): `get_products_services`, `save_product_service`, `delete_product_service`, `toggle_product_service_status`

**Discount Rules** (5): `get_discount_rules`, `save_discount_rule`, `delete_discount_rule`, `toggle_discount_rule_status`, `get_discount_applications`

**Dues Matrix** (1): `get_dues_matrix`

**SOA** (5): `generate_soa_pdf`, `generate_bulk_soa_pdf_filtered`, `get_recipients_for_bulk_soa`, `get_recipients_for_bulk_soa_by_month`, `send_soa_email`

**Delinquency** (12): `get_delinquents_list`, `get_delinquency_snapshot_dates`, `get_delinquency_snapshot`, `generate_delinquency_snapshot`, `get_property_standing_history`, `get_standing_trend`, `print_delinquency_snapshot_pdf`, `generate_bulk_delinquent_pdf`, `generate_bulk_delinquent_letters_pdf`, `get_delinquent_recipients`, `send_delinquent_letter_email`, `generate_delinquent_letter_pdf`

**Accounting / COA** (3): `get_chart_of_accounts`, `save_account`, `delete_account`

**Accounting / Journal Entries** (6): `get_journal_entries`, `get_journal_entry_detail`, `save_journal_entry`, `post_journal_entry`, `reverse_journal_entry`, `delete_journal_entry`

**Accounting / Fund Transfers** (2): `get_fund_transfers`, `save_fund_transfer`

**Accounting / Transactions** (3): `get_transaction_history`, `get_account_ledger`, `get_trial_balance`

**Accounting / Financial Reports** (5): `get_profit_loss`, `get_balance_sheet`, `get_cash_flow`, `get_aging_report`, `get_daily_expenses`

**Settings** (10): `save_settings`, `apply_arrears_event`, `import_data`, `save_module_config`, `save_portal_settings`, `get_import_template`, `save_billing_settings`, `auto_check_arrears`, `run_overdue_flagging`, `send_bulk_reminders`, `send_individual_reminder`

**Users** (12): `get_users`, `save_user`, `delete_user`, `toggle_user_otp`, `unlock_user`, `reset_user_password`, `bulk_update_users`, `change_password`, `update_profile`, `upload_avatar`, `remove_avatar`, `force_change_password`

**Announcements** (4): `get_announcements`, `save_announcement`, `delete_announcement`, `recall_announcement`

**Events** (5): `get_events`, `save_event`, `delete_event`, `get_event_rsvps`, `print_attendance_sheet`

**Violations** (4): `get_violations`, `save_violation`, `delete_violation`, `bulk_update_violations`

**Documents** (3): `get_documents`, `save_document`, `delete_document`

**Stickers** (3): `get_stickers`, `save_sticker`, `delete_sticker`

**Communications** (8): `get_communications`, `sync_communications`, `reply_communication`, `delete_communication_thread`, `mark_communication_read`, `mark_all_communications_read`, `get_notification_prefs`, `save_notification_prefs`

**Concerns** (8): `get_concerns`, `get_concern_detail`, `get_concern_summary`, `save_concern`, `update_concern_status`, `assign_concern`, `add_concern_comment`, `delete_concern`

**Inventory** (7): `get_inventory`, `save_inventory`, `delete_inventory`, `bulk_update_inventory`, `rent_equipment`, `return_equipment`, `get_rental_data`

**Bookings** (10): `get_bookings`, `save_booking`, `delete_booking`, `cancel_booking`, `get_booking_statistics`, `get_facilities`, `manage_facility`, `block_facility_dates`, `check_booking_availability`, `get_calendar_events`

**Maintenance** (12): `get_maintenance_list`, `create_maintenance_request`, `update_maintenance_request`, `get_maintenance_board`, `get_maintenance_stats`, `assign_maintenance`, `update_maintenance_status`, `add_maintenance_activity`, `rate_maintenance`, `get_maintenance_timeline`, `escalate_maintenance`, `get_maintenance_sla_report`

**Construction Permits** (20): `get_construction_permits`, `get_construction_permit`, `save_construction_permit`, `delete_construction_permit`, `update_permit_status`, `approve_permit`, `reject_permit`, `request_permit_revision`, `upload_construction_doc`, `delete_construction_doc`, `add_permit_comment`, `save_construction_worker`, `delete_construction_worker`, `assign_permit`, `get_permit_workflow`, `save_permit_workflow_step`, `delete_permit_workflow_step`, `reorder_permit_workflow`, `reset_permit_workflow`, `validate_permit_workflow`

**Gate Passes** (8): `create_gate_pass`, `get_gate_passes`, `get_gate_pass_detail`, `approve_gate_pass`, `revoke_gate_pass`, `scan_gate_pass`, `get_gate_pass_log`, `get_gate_pass_qr`

**DHSUD Reports** (8): `generate_dhsud_report`, `get_dhsud_reports`, `get_dhsud_report_detail`, `review_dhsud_report`, `submit_dhsud_report`, `download_dhsud_report`, `get_dhsud_coa_mapping`, `update_dhsud_coa_mapping`

**Fines** (4): `get_fines_data`, `create_fine`, `update_fine_status`, `delete_fine`

**Collection** (3): `get_collection_logs`, `log_collection_attempt`, `delete_collection_log`

**Tenant Management** (3): `get_tenant_records`, `add_tenant_record`, `delete_tenant_record`

**Tenants/Occupants** (3): `get_tenants`, `save_tenant`, `delete_tenant`

**Transfers** (3): `transfer_property`, `get_transfers`, `delete_transfer`

**Guard** (4): `get_guard_accounts`, `save_guard_account`, `delete_guard_account`, `get_gate_log`

**Reports** (2): `get_reports`, `get_audit_log`

**Audit Center** (11): `audit_dashboard_data`, `audit_collections_detail`, `audit_expenses_detail`, `audit_budget_variance`, `audit_reconciliation_history`, `audit_bond_refunds_detail`, `audit_delinquency_analysis`, `audit_save_report`, `audit_get_reports`, `audit_get_report_detail`, `audit_delete_report`

**Letter Templates** (9): `get_letter_templates`, `save_letter_template`, `delete_letter_template`, `get_letter_homeowners`, `send_single_letter_email`, `get_recipients_for_announcement`, `send_single_announcement_email`, `get_portal_migration_recipients`, `send_single_portal_migration_email`

**Backup** (4): `create_backup`, `list_backups`, `delete_backup`, `export_table_csv`

**Generic Data** (12): `get_data`, `get_property_details`, `get_pos_data`, `global_search`, `get_distinct_blocks`, `get_users_list`, `bulk_delete`, `get_all_bond_types`, `get_all_bookings`, `get_payment_years`, `get_data_health_report`, `get_system_overview`

**Lookups** (7): `get_lookup_values`, `get_all_lookup_values`, `save_lookup_value`, `delete_lookup_value`, `reorder_lookup_values`, `get_reference_data_summary`, `seed_lookup_category`

**Onboarding is SaaS-level only** — the in-tenant setup wizard (`setup_wizard.php`/`setup_wizard_ext.php`, `app/js/modules/setup_wizard.js`) was removed 2026-07-23. Provisioning now happens exclusively via `php/modules/saas_wizard.php` on hoaph.site before a tenant ever logs into their subdomain (`launch_hoa`, `save_wizard`, `test_wizard_smtp`, plus the officers/team/properties steps — see that file). `app/php/tenant_resolver.php` gates subdomain access on `saas_tenants.wizard_completed`.

---

## 22. Feature Roadmap

### 22.1 Completed Features

| ID | Category | Feature | Status |
|----|----------|---------|--------|
| 1-6 | Property & Resident Management | All features | DONE |
| 7-13 | Billing & Invoicing | All features | DONE |
| 14-20 | Financial Accounting | All features | DONE |
| 21-25 | Financial Reports | Core reports | DONE |
| 26 | Financial Reports | Budget Variance | TODO |
| 27 | Financial Reports | Financial Dashboard | TODO |
| 28-32 | Expense Management | All features | DONE |
| 33-37 | Community & Security | Core features | DONE |
| 38 | Community & Security | Gate Pass QR | TODO |
| 39 | Community & Security | Construction Permits | DONE |
| 40-42 | Amenities & Utilities | Core features | DONE |
| 43-47 | Amenities & Utilities | Advanced features | TODO |
| 48-53 | Administration & AI | Core features | DONE |
| 54 | Administration & AI | Voice | TODO |
| 55 | Administration & AI | AI Chat | TODO |
| 56 | Administration & AI | Tutorials | PARTIAL |
| 57 | Administration & AI | Setup Wizard | DONE |
| 58 | Administration & AI | Demo Access + Live Map | DONE |
| 59 | Billing & Invoicing | CC-on-File Subscription | DONE |
| 60 | Administration & AI | SaaS Setup Wizard | DONE |
| 61 | Administration & AI | 14-Day Free Trial | DONE |

### 22.2 Planned Features

| ID | Category | Feature | Phase |
|----|----------|---------|-------|
| 62 | Compliance | DHSUD Financial Transparency Reports | Phase 3 |
| 63 | Security | QR Code Gate Pass System | Phase 4 |
| 64 | Amenities | Visual Calendar for Facility Bookings | Phase 5 |
| 65 | Maintenance | Real-Time Maintenance Ticketing Dashboard | Phase 6 |

**Next available roadmap ID**: 66

### 22.3 Technical Debt Priorities

| Area | Severity | Description |
|------|----------|-------------|
| app.js monolith | CRITICAL | ~25,000+ lines in single file — needs ES module split |
| No build pipeline | HIGH | Vanilla JS with `<script>` tags — needs esbuild |
| No test coverage | HIGH | `tests/` directory sparse — needs PHPUnit + integration tests |
| Procedural PHP | MEDIUM | Flat function-based modules — incremental service extraction |
| Schema versioning | MEDIUM | Mix of numbered and named migrations — standardize |
| CSS fragmentation | MEDIUM | Inline styles + separate files — needs shared design tokens |

---

*This is the single source of truth for the La Belle HOA system architecture.*
*Every formula, process, and data flow in the system is documented here.*
*Update this document when implementing new features or changing business logic.*
