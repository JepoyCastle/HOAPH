# Sample data (HOAPH-16)

An optional, obviously fake HOA that an officer can look around in before entering real records, and remove in one click.

Code: `app/php/modules/sample_data.php` (loader, preview, removal), card on the tenant dashboard in `app/js/modules/dashboard.js`
(`loadSampleDataCard`, `confirmRemoveSampleData`). Tests: `tests/test_sample_data.php`, `tests/e2e_sample_data_ui.js`.

## What an officer sees

- **Empty HOA** (no properties, payments, invoices or dues; checklist not dismissed): a card "Want to look around first?" with **Load sample data**.
- **Sample data on**: an amber banner "Sample data is on" with **Remove sample data**. The dialog lists every record type that will go,
  and if the officer added records to sample properties (a payment they recorded, say) it names how many and asks them to tick a box.
- Anything else (an HOA that already has its own records): nothing is shown.
- Only `superadmin` and `admin` see it; the API needs `settings_edit` to load or remove and `settings` to read the status.

## What is created

All in one transaction, all labelled SAMPLE:

| Table | Rows | Notes |
|---|---|---|
| `owners` | 10 | `SAMPLE Homeowner 01..10`, `sampleNN@sample.invalid` (reserved TLD: no mail can reach a person), phone `0900 000 00NN` |
| `properties` | 12 | Block 900, lots 1-12, model `SAMPLE Model A`; lots 11-12 unsold (Vacant / For Sale) |
| `arrears` | 30 | dues for the last three full months at PHP 5.00 per sqm: lots 1-6 paid up, 7-8 owe the latest month, 9-10 owe all three |
| `payments` | 22 | receipts `SAMPLE-0001..`, cashier = the officer who loaded them; cannot disturb the real OR sequence (that counts numeric receipts only) |
| `announcements` | 2 | "SAMPLE: ..." |
| `events` | 1 | "SAMPLE: Annual General Assembly" |
| `concerns` | 2 | tickets `SAMPLE-0001/2` |
| `expenses` | 3 | receipts `SAMPLE-EXP-000N` |

No invoices, no journal entries (rows are inserted directly, so there is nothing to reverse), no portal accounts, no users.

## How removal stays safe

1. Every created row is recorded in `sample_data_rows (table_name, row_id)`, created on the first load. Removal never guesses from names or numbers.
2. Removal deletes the registered rows that still exist, plus **everything that points at a sample property or sample homeowner**:
   every table with a `property_id` or `owner_id` column (discovered from `information_schema`, so new tables are covered), the journal entries
   behind removed payments/expenses, and the child tables listed in `SAMPLE_DATA_CHILD_LINKS` (invoice lines, invoice payments, ticket comments,
   permit children, RSVPs, reconciliation lines, journal lines). Nothing else is touched.
3. Records the officer added to sample properties are previewed as "Added by you" and need a second explicit confirmation (`confirm_attached`).
4. Removal is **refused** while one of the officer's own (non-sample) properties is linked to a sample homeowner.
5. Load only into an empty HOA, so sample and real records never share a report by accident.
6. Load and removal are each one transaction: a failure rolls back completely. Both write an audit-trail entry (`SAMPLE_DATA_LOADED` / `SAMPLE_DATA_REMOVED`).
7. A schema guard test fails if a table that points at a property or owner has no `id` column, or a declared child link stops existing.

## Interactions with the rest of the system

- **Billing**: `saas_billing_count_hoa_properties()` skips registered sample properties, so sample data is never billed (PHP 5 x properties).
  It checks that `sample_data_rows` exists first (`information_schema`), so tenants that never loaded sample data are unaffected.
- **Getting started checklist**: "Add homeowners / properties / record first payment" ignore sample rows, and the counts in their hints are the real ones.
- **Reports, SOA, dashboard KPIs** include sample rows while they are loaded (that is the point). Bulk email to "all owners" would try the
  `.invalid` addresses and fail harmlessly.
- **Audit trail** rows are hash-chained and are never deleted: one load/remove cycle leaves two rows.

## Emergency removal by hand

Only if the dashboard cannot be used. Back up the tenant database first, then, as the tenant's DB user:

```sql
-- what is registered
SELECT table_name, COUNT(*) FROM sample_data_rows GROUP BY table_name;
-- the simplest safe subset: the sample homeowners, properties and what hangs off them is what removal does;
-- prefer fixing the cause (relink a real property away from a sample homeowner) and using the dashboard button.
```

## Verified

- Local: 54 PHP checks on the real tenant schema (`tests/prod_schema.sql`, native prepares) and 26 real-browser checks; mutation-checked
  (disabling the billing or checklist exclusion fails the suite). Full PHP sweep 82/94, the 8 failures identical on the unmodified tree.
- Live (2026-12-05, QA tenant `qatest-riverside-hoa`, empty before and after): one load / inspect / remove cycle through the deployed code on
  MySQL 8: 82 records created, billing count stayed 0, checklist stayed undone, every table back to its row count (the only residue: two
  audit-trail rows and the empty `sample_data_rows` table). Not exercised on production: the logged-in dashboard screens (needs the QA `.env`).
