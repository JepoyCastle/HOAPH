# HOA PH backlog: Batch 2 (onboarding) report, 2026-12-05

Committed on `security/phase-0-containment` (still not pushed: the repo is public), deployed, verified live where it can be without a login.

## 1. Re-audit first

A read-only audit of every Batch 2 item against the current code and live data found much already fixed by earlier work, so I did not touch it: **#14** (true property count, no cap, one trial sentence; shipped with the pricing work), **N1** (module-disabled message names the module), **N3** (review step shows address/TIN/DHSUD/billing start), **N5** (server rejects a negative penalty), **N6** (no "999+ days" prompt for new accounts), **N7** ("Ready to go" hidden until both boxes ticked), **N8**, **N9** (contact email prefilled), **N10** (team role defaults to the least-privileged role), **N16** (billing start defaults to the current month for new tenants).

## 2. Items done

| Item | Commit | Live |
|---|---|---|
| **#15** a new tenant starts clean: demo SMTP, the demo's 8.00/sqm and 32.00 rates, invoice numbering from 133, the 1500-property cap, "wizard completed", a stray "test" product (the address/phone/TIN/logo were already blanked). Placeholder SMTP no longer counts as "own mail server", so legacy tenants that hold it fall back to the platform mailbox | `62b7120`, doc `ef3f376` | code path checked on the QA tenants; seed cleanup is unit-tested (new tenants only) |
| **#16** the setup wizard is optional: officers get into their HOA system as soon as it is provisioned; the wizard is "Finish setup (optional)", resumes at the step after the furthest saved, and says progress is kept. Portal switch available in the trial. A follow-up fixed wording that claimed invitation emails were sent | `d952be7`, `1c52db0` | Riverside with `wizard_completed = 0`: officer app, portal and guard portal opened (200); with the trial also expired: 402 / 403 |
| **#19** register form: first-error focus, distinct "repeat your password", eye button stays in its field, errors clear as you type, eye on confirm, cookie banner never covers the CTA | `2ad431d` | live page checked in a real browser |
| **#20** long addresses wrap; **"Wrong email? Change it"** corrects the visitor's own pending sign-up (same user and tenant, old link retired, new link to the new address) instead of creating a second tenant | `2ad431d` | live API probe: 1 user / 1 tenant after the correction, a different browser cannot touch it, a verified account is never replaced |
| **#21** the delete-account password field is in a form; login errors behave like the register form's | `51823e6` | |
| **#22 / N12** wizard shows which field is wrong (red, message under it, focused), sticky Save & Continue, step dots on one row at 400px | `9236397` | automated browser test at 400px |
| **N11** "21th/22th/23th" in the tenant settings day pickers | `83f7b9e` | tenant app `sw.js` 20261205a |
| **N14 / N15** removed wizard controls that do nothing (3 feature flags; 2 late-fee fields the system never reads) | `22ba76e` | |

Live assets: `saas_app.js?v=20261205c`, `saas_wizard.js?v=20261205d`, tenant `sw.js` `hoaph-sw-v4-20261205b` (bumped for the sample-data card). Local and live files match (0 differ).

## 3. Not done, and why

- ~~**#16 sample data**~~ **Built afterwards on your say-so (commit `b5b80e6`, see `docs/SAMPLE_DATA.md`)**: a registry records every row the loader creates, so removal deletes exactly those rows plus what hangs off sample properties/homeowners and nothing else. Sample properties are never billed and do not tick the checklist. Live-tested through the deployed code on the empty Riverside QA tenant (one load/remove cycle, every table back to its row count; two audit-trail rows remain because the chain is never edited).
- **N2** (login screen stays up): not reproducible from the code (the app shell replaces it synchronously); I changed nothing. If you see it, tell me the steps.
- **N13** (broken logo): the app already hides the demo logo and shows an initials mark. I did not invent a default logo image.
- **Logged-in live checks**: the wizard at 400px, the optional-wizard dashboard and the officer's first login on production need a login, which needs your `.env` (QA-SIGNUP). They are covered by real-browser tests with a mocked API (44 + 34 checks).
- The first-import seed cleanup runs only for a brand-new tenant, so its live proof is the QA-SIGNUP run.

## 4. Behaviour changes that touch real tenants

- **tribal-software-philippines** (wizard never finished) used to be sent to the wizard; it can now open the HOA system until its grace ends on 2026-12-08. **ecoverde-sierra** is unchanged (its wizard is done; it locks on 2026-12-08 12:51 PHT).
- Tenants that still hold the demo SMTP (all four today) now send password resets, OTPs and notices through the platform mailbox instead of failing silently.

## 5. Tests

`test_saas_auth` 292 (new group 11: 36 checks on correcting a pending sign-up), `test_onboarding_seed` 25, `test_wizard_resume` 13, `test_tenant_resolver_lock` 138, `test_pricing_copy` 54, `e2e_signup_ui` 34 and `e2e_billing_ui` 44 (real browser; the sign-up one fails on the previous JS). Unchanged baselines: frontend modules 2 known failures, ESLint 1 error per file as before.

Incident: an SSH reset aborted two deploys midway; both left `.__new` staging files and changed nothing live. I removed them and redeployed. (`scripts/deploy_vps.ps1` should clean its staging files on failure: small follow-up.)

## 6. Decisions and inputs for you

1. ~~**Sample data**~~ Decided: build it. Done, see section 3.
2. A **default logo image**, or keep the initials mark?
3. Same blockers as Batch 1: repo Private, `.env` for QA-SIGNUP, email provider, the placeholders, and a legal read of the Terms and Privacy changes.
