# HOA PH backlog: Batch 0 + Batch 1 report (2026-12-04)

Everything below is committed on `security/phase-0-containment` (not pushed: the GitHub repo is still public), deployed to the VPS and verified live. Secrets were never printed, committed or sent.

## 1. Items done

| Item | Commit(s) | Live version / marker |
|---|---|---|
| Baseline of what was already live | `e2bfde4` | local tree = production (content hash) |
| Per-file deploy tool (labelled backups, lint, rollback, smoke checks) | `18f6085` | `scripts/deploy_vps.ps1 -Files -Label` |
| HOAPH-25 www/index.html redirects, 14 footer links | `0df7748` | `scripts/check_canonical_urls.sh` 20/20 |
| HOAPH-11 branded platform email (From unchanged) | `685264f`, `c88bb50` | `saas_mail.php` |
| HOAPH-23 verify answers in <1 s, provisioning in a worker | `0f4cb97` | migration 046; `hoaph-provision.timer` |
| HOAPH-13 Terms + Privacy consent at sign-up | `dd7fc38` | migration 047 |
| HOAPH-18 working "Request a new link" with rate limits | `d0f8d5f` | migration 048 |
| HOAPH-12 signed in after verify (registering browser only) | `9b45519` | |
| HOAPH-LOGIN-LIMIT login brute-force limits never fired (found while testing) | `a3c31a4` | officer and platform-admin login |
| HOAPH-17 one trial per mailbox, no account enumeration | `f4c428b`, `d041f25` | migration 049, backfill run |
| PRICING 1/3 billing engine at PHP 5.00 per property per month | `06037b5` | |
| PRICING 2/3 the new price on every page | `2700fb8` | |
| PRICING 3/3 trial lock | `2ffb506` | |

Live asset versions: `saas_app.js?v=20261204j`, `saas_wizard.js?v=20261204d`, tenant `sw.js` `hoaph-sw-v4-20261204a`. `scripts/verify_parity.sh`: 0 files differ between local and live.

## 2. Backups (`/root/deploy-backups/`)

`batch0-qatest17-20261204115147`, `HOAPH-25-20261204195435`, `HOAPH-11-20261204201514`, `HOAPH-11-fix-20261204201807`, `HOAPH-23-ops-20261204123511`, `HOAPH-23-20261204203619`, `HOAPH-13-ops-20261204125322`, `HOAPH-13-20261204205330`, `HOAPH-18-ops-20261204125936`, `HOAPH-18-20261204205936`, `HOAPH-12-20261204210710`, `HOAPH-LOGIN-LIMIT-20261204211236`, `HOAPH-17-ops-20261204131932`, `HOAPH-17-20261204211945`, `HOAPH-17-pad-20261204212257`, `HOAPH-PRICING-1c-20261204214002`, `HOAPH-PRICING-2-20261204214728`, `HOAPH-PRICING-2-app-20261204214850`, `HOAPH-PRICING-3-app-20261204215421`, `HOAPH-PRICING-3-20261204215434`. The `-ops-` ones hold a dump of `hoaph_saas_db` and the migration files.

## 3. Live QA (pass/fail with evidence)

All live checks ran against QA tenants or throwaway rows; no passwords were typed into any production page, no payment or checkout was started.

- **HOAPH-12 PASS (API level).** Registering browser: verify returns `session: true`, `first_visit: true`, cookie HttpOnly + Secure + SameSite=Strict. Another browser: verified, `session: false`, dashboard 401. A later login: `first_visit: false`. Used link elsewhere: 409 `already_verified`. Cross-site guard: evil Origin 403, `Sec-Fetch-Site: cross-site` 403, form POST 415, old cached GET 404. Real browser: new JS loaded, bad token shows "Verification link not found", login subtitle updated, both consent boxes unticked.
- **HOAPH-LOGIN-LIMIT PASS.** Before: 12 wrong passwords, all 401. After: 401 x10 then 429 (officer login); 401 x5 then 429 (platform admin login).
- **HOAPH-17 PASS.** New address, same address, `QA-...@EXAMPLE.TEST` and `+alias` variants all returned the identical JSON and created no rows; an unverified duplicate got a fresh link for the same account; stored throttle keys are 64-char hashes. Response time first leaked (0.6 s throttled vs 1.9 s new); after the pad all were 1.9 to 2.4 s.
- **PRICING 1 PASS.** Riverside (0 properties): dashboard and billing say "no properties", Subscribe blocked, a direct checkout call refused 409 with nothing created. Lakeside (1 property): `1 x 5.00 = 5.00`, can subscribe. Removed routes (`validate_card`, `apply_migration_credit`, `change_billing_cycle`) return 404. Invoices/subscriptions/payments counts unchanged (0/1/0).
- **PRICING 2 PASS.** No `349`, `SWITCH2HOAPH`, `MOST POPULAR`, `first 500` or `0.70` on any live page. Calculator: 200 properties = 1,000; 1,000 = 5,000; 3,000 = 15,000.
- **PRICING 3 PASS.** Riverside with its trial moved 30 days back: officer page and API 402, portal page/API and guard page/API 403 "Service paused"; 10 days back (grace): open; original `2026-12-10 08:22:37` restored and open again.
- **NOT DONE: QA-SIGNUP** (real-inbox sign-up of "QATEST Hillside HOA"). Needs `.env` (see section 6). Until then the real new-tenant provisioning path (database create, schema import, certificate), the real email rendering and the browser auto-login have not been seen end to end; the worker was proven live on Riverside in HOAPH-23.

Automated suites (all passing): auth 262, mail 80, provisioning queue 56, platform password 13, billing engine 138, pricing copy 53, tenant-resolver lock 116, billing UI in a real browser 40. Unchanged baselines: frontend modules 250 pass / 2 fail, whats-new 14/14, ESLint 1 error + known warnings in each JS file.

## 4. Incidents

- PRICING 1 deploy was **auto-rolled back twice** by the smoke check: a function name I added (`saas_count_tenant_properties`) already existed in `saas_wizard.php`, so `/php/api.php` returned 500 for a few seconds each time. Renamed, and the billing test now loads every module the way `api.php` does. Third deploy succeeded.
- Earlier, a proof script left Riverside in `pending_verification`; restored from the row backup within minutes (HOAPH-23).

## 5. Test data

Created and deleted: throwaway `@example.test` accounts and tenants on the platform database, login-attempt and rate-limit rows, temporary owner logins on tenants 16 and 17 (all removed, counts verified 0). Temporarily changed: Riverside `trial_ends_at` (restored exactly). About 8 verification/notice emails were handed to the platform Gmail for `@example.test` addresses; bounce notices may reach the platform mailbox.

Cannot be deleted yet (go away with the tenant at the end): tenant 17 `property_events` 3844-3846, `payment_deletions_log` x3, `voided_or_numbers` x3 and hash-chained `audit_log` rows from Batch 0; QA tenants 16 and 17. Local only: a stray XAMPP database `hoaph_saas_db` (the sandbox would not let me drop it).

## 6. What I need from you

1. Make `JepoyCastle/HOAPH` **Private**, then I push both branches.
2. Create `C:\xampp\htdocs\hoaph\.env` with `QA_TENANT_USER`, `QA_TENANT_PASS`, `QA_SIGNUP_EMAIL`, `QA_SIGNUP_PASS` (a mailbox of yours that does not normalize to an existing account's: `+tag` and Gmail dots are ignored now). I never print them. Then I run QA-SIGNUP.
3. Email: pick the provider for the no-reply cutover (Supabase is not an SMTP service). Placeholders to fill: DMARC report mailbox (`_dmarc` TXT `v=DMARC1; p=none; rua=mailto:{{PLACEHOLDER}}`; see `docs/EMAIL_DNS_RUNBOOK.md`), support/Reply-To mailbox, footer company name and address, ops alert inbox.
4. **Review the legal wording** I changed: Terms section 3 and Privacy sections 2, 5 and 6 (effective date and versions now 2026.12). I did not run it past counsel.
5. Heads-up: the trial lock locks **ecoverde-sierra on 2026-12-08 12:51 PHT** (tribal's setup wizard is incomplete, so it is already gated). I did not email anyone. Say if you want a note sent to ecoverde first.

## 7. Known gaps and follow-ups (not done)

- A real PayMongo payment has never been exercised (not allowed). The webhook is covered by tests with a faked gateway; PayMongo publishes no minimum for checkout sessions, so a very small first payment could still be refused by the gateway (we show a generic error and void the invoice).
- Pre-account takeover (someone registers your address first, you verify from another device) is narrowed but not closed; fix is to force a password set on an unbound verify.
- The lock cache lasts up to 5 minutes after a trial lapses.
- Tenant mail still falls back to `setFrom(smtp_user)` in about 15 places (needed before the email cutover); wildcard certificate (100-name cap); long-slug database name collision; `forgot_password` limiter; remember-me tokens not revoked on password change; no renewal reminder or trial-ending email; self-serve linked-HOA slots are 0; pre-existing: FAQ anchor does not scroll.
