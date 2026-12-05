# HOA PH backlog: Batch 3 (admin-app bugs) report, 2026-12-05

Committed on `security/phase-0-containment` (still not pushed: the repo is public), deployed to the VPS in 15 small backed-up batches, verified live where that is possible without a login. Local and live files match (`scripts/verify_parity.sh`: 0 differ).

## 1. What was decided (your answers)

| Question | Decision | Where it is in the product |
|---|---|---|
| Delete a property | Superadmin only, and only when nothing is attached | New `properties_delete` permission (superadmin template only); the refusal names what is attached |
| Owner names in capitals | Keep capitals everywhere | No code change; documented as intended |
| Add Owner | Pick a lot and an acceptance date | Add Owner form, one transaction with the lot link |
| Which month are dues billed for | Each HOA chooses | Settings > Billing and Fees, superadmin only: **the month after** (default: November dues are billed in December), **the same month**, or **the month before** (billed in October). Stored as the existing `mod_billing_period_offset` |
| Payment split when the amount is short | Officer chooses, membership first by default | A chooser in the payment review, only when the amount cannot cover membership and the unpaid dues |
| OR numbers | Never suggest a deleted number again; typing one is allowed | `get_next_receipt_number` skips deleted numbers of the same receipt type and year |
| Announcement email | Email on publish, drafts silent | Save draft / Publish; one guarded UPDATE, so a double click cannot email twice |

## 2. Items done

| Item | Commit | Live evidence |
|---|---|---|
| **N13** default logo: an HOA with no logo of its own shows the HOA PH shield (header and login), shipped inside the app so it cannot be a broken link. Your three brand files are kept in `docs/brand/` | `6103fcf` | `img/brand/*` served 200 after deploy 12 |
| **INT-SAVE** PayMongo save with empty boxes now names what is missing (HTTP 400 on the server, no request at all from the browser), a blank box never erases a stored value | `8cc8f78` | probe: refused, nothing written |
| **A11Y** 31 icon-only controls named across the officer app, portal and guard portal; header account menu, notification panel, sidebar group headings (keyboard controls, still named in the collapsed rail), phone drawer (closed = inert, Escape closes), receipt links named and escaped | `a90b714` | 45 real-browser checks |
| **PROP-LIST** "Showing x to y of N" no longer counts block headings; a failed `get_properties` shows the reason and Try again instead of "no lots" | `a90b714` | same |
| **ANN** announcements get a Draft state (migration 050, `announcements.is_draft`, rollback hides drafts rather than publishing them); drafts stay out of the portal, the dashboard and all email; Priority and Category always have values; the empty "HOA Announcement" per-row email button is gone; "Posted By" filled; the dashboard "announcements this week" notice (which queried columns that do not exist) works | `6796303` | probe: draft saved, 0 emails, default list excludes it, drafts list includes it, row deleted afterwards |
| **PROP-DEL** guarded delete | `d23ea87` | probe: plain admin gets 403 and the lot survives; unknown id is 404 |
| **OWNER-LOT** Add Owner with lot and acceptance date; the green "register owner" button on an empty Properties row opened nothing, now opens Add Owner with the lot chosen | `15b528c` | code path via probe; 31 PHP + 48 browser checks |
| **DUES-MONTH** one planner (`plan_dues_months`) decides which months a lot owes; saving a lot, the preview, the backfill, the automatic monthly run and the database event all follow the HOA's rule; officers are told why nothing is owed yet instead of "No outstanding dues" | `306b1eb` | probe: the rule resolves and a hypothetical lot plans the right months |
| **SOA-LABEL** a statement for a lot with no dues yet says "No charges yet. The first dues, for November 2026, are billed in December 2026." (PDF and email) | `668000e` | probe: statement data carries the note, the PDF renders on the server, then Lot 8's acceptance date is restored and the note is gone again |
| **PAY** payments: chooser; tender no longer opens with a phantom month of advance dues; deleted OR numbers never suggested; bulk delete of payments now goes through the single-payment handler; "Processed by" filled | `aac4666` | probe: OR suggestion is past every number in use and every deleted number; bad membership shares refused with 422 and nothing written; the payments list query runs on MySQL 8 |
| Version bump for the deploy | `fb56600` | see section 4 |

All 24 checks of the server-side live probe on the Lakeside QA tenant passed (throwaway rows deleted; Lot 8's acceptance date restored).

## 3. Findings (things the work turned up)

Fixed in this batch:
1. **Root cause of the "November dues missing" bug:** three code paths each chose their own last month to bill (saving a lot used the calendar month, the backfill used the billing-month setting, the automatic run was hard-wired to the previous month). One planner now serves all of them, and a fine or penalty row for a month no longer hides that month's dues.
2. **The per-row announcement email button** posted only an id to a handler that ignores it (an empty mail), and the old checkbox could email a draft. Both removed.
3. **The "register owner" button** on an empty Properties row was dead.
4. **Bulk payment delete** skipped the deletion log, the voided OR number, the journal-entry and invoice reversal, and the membership-flag revert. It now does what single delete does.
5. **Auto-run "already billed" check** counted penalty rows, so a penalty could stop a whole automatic run. Fixed with finding 1.
6. **The app's page-wide submit guard never matches `#owners-form`**: the form's hidden `name="id"` input shadows `form.id`, so the double-click protection the other forms get did not apply. The owners form now has its own in-flight guard (`15b528c`); other forms with an `id` input may have the same blind spot (not audited).

Open, not fixed (listed for you to decide):
7. **No duplicate-OR check on live payments.** Typing an OR number is allowed by your decision, so two payments can carry the same number. A warning (not a block) when the typed number is already used would close it. Offered as a follow-up.
8. **Lots with generated arrears block delete** by design (arrears are attached data); to remove such a lot the arrears must be cleared first.
9. **Pro-rate rounding:** the PHP and SQL pro-rate paths can differ by 1 centavo.
10. **Tests:** `tests/prod_schema.sql` has drifted from the real schema (`test_payment_source_arrear` passes 6 of 19 and `test_car_sticker_variants_integration` dies with a fatal error on HEAD and before my changes alike). `test_billing_period_offset.php` dies with a fatal error yet reports 0 of 0, which the sweep counts as a PASS. Sweep today: 88 passed, 8 known failures (unchanged), 4 skipped.
11. **`log_action` silently falls back to a plain, unhashed INSERT when `php/audit_chain.php` is not loaded.** A CLI script that logs must `require` it (see section 5).
12. **Tenant migration ledgers (`schema_migrations`) stop at 036**; every tenant migration after that is applied by hand and is not recorded. Tenant DB users cannot run DDL, so migration 050 was applied as root MySQL on the four tenant databases and mirrored into the server-only provisioning `schema.sql` (one line; backups below).
13. `nllbhoainc.site` is a separate legacy app with its own database. The demo site and its database no longer exist, so `scripts/seed_demo_data.php` is stale.

## 4. Deploy record

| Label | Backup folder (`/root/deploy-backups/`) | Files |
|---|---|---|
| migration 050 | `batch3-mig050-20261205004552` | `ALTER` on the 4 tenant databases (`is_draft`; run twice) |
| provisioning schema | `batch3-provschema-20261205004611` | `/opt/hoaph-saas/provisioning/schema.sql` (+1 line) |
| B3-1 | `HOAPH-B3-1-20261205084651` | `php/database.php` |
| B3-2 | `HOAPH-B3-2-20261205084709` | `calculations.php`, `arrears.php`, `helpers.php`, `lookup.php` |
| B3-3 | `HOAPH-B3-3-20261205084746` | `owners.php`, `payments.php`, `generic_data.php`, `properties.php` |
| B3-4 | `HOAPH-B3-4-20261205084824` | `pdf_generators.php`, `soa.php`, `settings.php`, `announcements.php` |
| B3-5 | `HOAPH-B3-5-20261205084902` | `dashboard.php`, `integrations.php`, `portal_api.php` |
| B3-6 | `HOAPH-B3-6-20261205084928` | `api.php` |
| B3-7..10 | `HOAPH-B3-7-20261205084948` .. `HOAPH-B3-10-20261205085131` | 16 module scripts (`accounting.js` .. `workflow_builder.js`, incl. `payments.js`, `properties.js`, `owners.js`, `settings.js`, `announcements.js`) |
| B3-11 | `HOAPH-B3-11-20261205085214` | portal and guard portal pages |
| B3-12 | `HOAPH-B3-12-20261205085241` | `img/brand/*` (default logo) |
| B3-13 | `HOAPH-B3-13-20261205085312` | `index.html` (script versions) |
| B3-14 | `HOAPH-B3-14-20261205085325` | `js/app.js` |
| B3-15 | `HOAPH-B3-15-20261205085343` | `sw.js` |

Every folder holds a `MANIFEST` and a `ROLLBACK.sh`. Live versions: `app.js?v=1796432012`, service worker `hoaph-sw-v4-20261205c` (`sw.js?v=20261205c`).

## 5. Test data and leftovers

- **Deleted:** every probe announcement; the probe's lot change was restored (Lot 8 back to its original acceptance date).
- **Left on Lakeside (QA tenant 17), removed when the tenant is dropped at the end of the project:**
  - Four audit-log rows (ids 7633 to 7636: `ANNOUNCEMENT_DRAFT_CREATE` x2, `ANNOUNCEMENT_DELETE` x2) that **have no hash**. My probe script did not load `audit_chain.php`, so `log_action` fell back to plain inserts (finding 11). `scripts/verify_audit_chain.php` on this tenant reports `ok: false` with exactly those four ids and nothing else; the other tenants have no unhashed rows. The chain code treats an unhashed row as a known gap (the next real row chains to the last hashed row), so later rows verify normally. **I did not seal or edit them:** an audit row is never rewritten, and a QA tenant that is about to be dropped is not worth an exception. If you want them sealed with the official hash function anyway, say so and I will do it explicitly and re-verify. No scheduled verifier runs on the server, so no false alarm will fire.
  - Batch 0 leftovers (property events 3844 to 3846, three payment-deletion log rows, three voided OR numbers, their hashed audit rows).
- Nothing was created on the real tenants (ecoverde-sierra, tribal-software-philippines) except the additive, backed-up `is_draft` column.

## 6. Tests

New PHP suites: `test_announcement_drafts` 60, `test_dues_month_rule` 58, `test_integrations` 32, `test_owner_lot_link` 31, `test_payment_split_or` 45, `test_property_delete` 105. New real-browser suites (stubbed API): `e2e_admin_shell_ui` 45, `e2e_announcements_ui` 54, `e2e_integrations_ui` 22, `e2e_payments_split_ui` 33, `e2e_properties_owners_ui` 48, `e2e_settings_billing_rule_ui` 20. The new suites were mutation-tested (each deliberate break fails a named check). Baselines unchanged: frontend modules 250 pass / 2 known failures, ESLint per-file counts, phpstan level 5.

## 7. Not verified live, and why

Logged-in checks on production (the officer UI for the draft buttons, the payment chooser, Add Owner, the Settings control, the phone drawer) need a login, which needs your `.env` (QA-SIGNUP). They are covered by real-browser tests against the real `app.js` and module files, and the server paths behind them by the live probe.

## 8. Decisions and inputs for you

1. **Batch 4 (marketing): go?** At the start I will ask GA4 or Plausible (behind cookie consent).
2. The default logo is in place; the marketing pages will use `docs/brand/` (light and dark wordmark) in Batch 4.
3. Offer: a **duplicate-OR warning** when a typed number is already used (finding 7).
4. Offer: seal the four unhashed Lakeside audit rows (section 5), or leave them until the tenant is dropped.
5. **Clock:** ecoverde-sierra locks on **2026-12-08 12:51 PHT** and tribal-software-philippines on **2026-12-08 18:24 PHT** (trial + 15-day grace ends) unless they subscribe.
6. Same blockers as before: repo Private (then I push), `.env` for logged-in live checks, email provider and DMARC, the placeholders, and a legal read of the Terms and Privacy changes.
