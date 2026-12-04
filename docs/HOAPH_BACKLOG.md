# HOA PH backlog — hoaph.site

Open issues to revisit when Cursor credits are available. Compiled Thu Nov 26, 2026 (Asia/Manila / PHT) from the marketing crawl (~7:58–8:10 AM), the first signup run (~8:19–8:25 AM), and the second signup run that narrowed the wizard 403 (~9:29–9:41 AM). Buyer lens: a Philippine property manager or HOA officer. Do not publish signup screenshots unredacted (several show the owner email). This file does not repeat that address.

## Status

The marketing story and the ₱349 / 14-day-trial offer are strong, but the public site does not prove the product (stock photos, no HOA names, Gmail-only contact, almost no SEO), and a new trial still cannot reach the HOA system. Two test accounts were created — **QATEST Riverside HOA** and **QATEST Lakeside HOA** (id 17). **Neither got past wizard step 1.** `POST php/api.php?action=save_wizard` returns 403 with body `{"status":"error","message":"Invalid CSRF token."}` even though `login`, `get_dashboard` and `get_wizard` return 200 and the client sends back the token `get_dashboard` just issued. This is a CSRF / session bug, not a WAF or field-content issue. **Everything behind that step is untested:** wizard steps 2–10, properties, dues, payments, SOA, announcements, invites, the guard and homeowner portals, and linked HOAs. PayMongo checkout, forgot-password, email-change and delete-account were also not exercised.

## P0 — Blockers

Fix these before any other signup or onboarding work. Until step 1 saves, no officer can enter the product.

| # | Problem | Fix | Area | Effort |
|---|---|---|---|---|
| 1 | Wizard step 1 `POST php/api.php?action=save_wizard` returns **403** after ~15–20s (first run) or immediately with a toast (second run). Body is always `{"status":"error","message":"Invalid CSRF token."}`. Reproduced on both test tenants, with only required fields, after reload, and after logout/login. Session is otherwise valid: the client sends the `csrf_token` from `get_dashboard` as `X-CSRF-Token`. | Find why `save_wizard` rejects the token it just issued (session key / `portal_session` vs `PHPSESSID`, regeneration on `get_*`, `session_regenerate_id()`, `session_write_close()` races, header vs body). Make a successful register → verify → login → save step 1 return 200. Add a regression test. | onboarding | M |
| 2 | The only visible failure is a 4-second toast of the raw **Invalid CSRF token.** (`signup/29-wizard-step1-invalid-csrf-toast.png`). On the first run no error was visible at all. | Show a persistent inline alert and a human message (e.g. “Your session expired. We refreshed it — please try again”). Auto-refresh the token once and retry the save. Never surface raw CSRF / stack text to an officer. | onboarding | S |

## P1 — Conversion and trust

These are what a board or property manager will judge before, and just after, signing up.

| # | Problem | Fix | Area | Effort |
|---|---|---|---|---|
| 3 | Every marketing image is an Unsplash stock photo, including the “See It In Action” “Dashboard” card (a stock-market chart). | Replace with anonymized real screenshots (dashboard, billing run, SOA, aging, homeowner and guard portals on a phone). Add a 60–90s demo video. Use `{{PLACEHOLDER: video URL}}` until the file exists. | marketing | M |
| 4 | Hero is generic (“The Complete HOA Management Platform”): no Philippines, no audience, no price; primary CTA is “View Pricing.” | Rewrite with a PH-specific H1, “₱349/month flat for up to 500 lots,” primary **Start 14-day free trial**, secondary **Book a 20-min demo** (`{{PLACEHOLDER: booking URL}}`), and micro-copy “No credit card · Free Excel migration · Data Privacy Act–compliant.” Put a real product visual above the fold. | marketing | S |
| 5 | Zero social proof: no HOA names, lot counts, testimonials, or case study, even though the system runs at a real HOA. | Proof strip + one case study + 1–3 officer quotes, hidden behind flags until filled. Use only `{{PLACEHOLDER: …}}` — never invent names, numbers, or quotes. | marketing | M |
| 6 | Trust/contact layer is only `hoamsph@gmail.com` plus a form. No phone, Viber, Messenger, city, DTI/SEC/BIR, or “Book a demo.” Founder is named only in the footer credit. | Add Messenger, Viber, mobile, a domain email (`{{PLACEHOLDER: hello@hoaph.site}}`), city, registration line, and a demo booking link — all placeholders until supplied. Name Jefferyl Castillo on About with `{{PLACEHOLDER: photo}}` and the HOA only with permission. Footer trust block. Contact subjects: “Request a demo,” “Multiple HOAs / property manager.” | marketing | M |
| 7 | “Up to 5 linked HOAs under one account” is buried in pricing. There is no property-manager page. Linked HOAs were not tested (wizard blocked). | Add `/property-managers.html` describing only what the code actually does (verify multi-HOA switching, per-HOA books, roles). Do not claim a consolidated view unless it exists. | marketing | M |
| 8 | ROI table implies letting the bookkeeper go and “revenue leakage ₱0.” Feature/module counts disagree across pages (56+/43+ vs 67/56 vs 9 vs “Eight”). Overclaims include “zero errors,” “bank-grade,” “OWASP compliance.” Pricing says “QR Ph passes” (QR Ph is the payment standard). Homeowners “Get Started Free” creates an HOA account. Single plan has a “Most popular” ribbon. | Unify or drop counts from one source (roadmap data). Soften unsourced stats and overclaims. Fix “QR gate passes.” Point homeowners to “Log in to your HOA portal” / “Recommend HOA PH to your board.” Drop the ribbon. Let the ROI table follow the slider with a conservative scenario. | marketing | S |
| 9 | Home FAQ does not address Data Privacy Act / NPC, board turnover, GCash/Maya (proof-upload today, gateway on the roadmap), Tagalog support, or DHSUD / RA 9904. No short security page for boards. | Add those FAQ answers (only verifiable facts) and a `/security.html` page (HOA = PIC, HOA PH = PIP, isolation, backups, DPO, `{{PLACEHOLDER: NPC registration}}`, DPA on request). | marketing | M |
| 10 | No “switch from Excel” path or a one-pager an officer can take to a board meeting. | Add `/switch-from-excel.html` (real CSV templates from the import module, SWITCH2HOAPH terms) and a printable board pitch kit. | marketing | M |
| 11 | Verification email is sent from **`hoamsph@gmail.com`**, as plain text, with a raw token link, and expires in 24 hours. That hurts deliverability and trust. | Send from a domain address such as `{{PLACEHOLDER: no-reply@hoaph.site}}`. Publish SPF, DKIM and DMARC for `hoaph.site` (list the DNS records if they must be added by hand). Branded HTML + plain-text: button, pasteable URL, expiry, who it’s from. | signup / infra | M |
| 12 | After verify, the screen says “Check your email for login credentials” and requires a manual login. The officer already set the password. First login says “Welcome back.” | Auto-create the session and land on the dashboard or a checklist. Change the copy. Keep the used-link 409 and add “Already verified? Log in.” Don’t say “Welcome back” on a first visit. | signup | S |
| 13 | Register has no Terms or Privacy consent. Acceptances exist only on wizard step 10, which was never reached. | Required, unticked-by-default checkboxes for Terms and the Data Privacy Notice (RA 10173), linking `/terms.html` and `/privacy.html`, before create. Keep the launch re-affirmation. | signup | S |
| 14 | Dashboard shows properties **0 / 999999**. Billing shows **1 property / 500** and “counted from your registered properties” even when none exist (`Math.max(1, …)`). Trial copy disagrees with itself: “14-day free trial,” “extend access by 15 days,” and Billing’s “lock in your rate.” | One cap (Community = 500) and a true count (0 until a property is registered). One trial sentence everywhere. | onboarding | S |
| 15 | Wizard step 1 **seeds dummy data server-side** via `get_wizard`: address “Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas,” phone `(043) 555-1234`, TIN `000-000-000-000`. These could be printed on SOAs and receipts if an officer clicks through. | Store empty defaults. Use HTML placeholders only. Pre-fill only the HOA name and contact email the officer already typed. | onboarding | S |
| 16 | A new trial is told to “Finish the setup wizard to access your HOA system” (10 steps, 1–2 required). Account withholds portal management until a paid subscription. There is no sample-data HOA or getting-started checklist. | Progressive onboarding: enter the product after verify; required steps only; skip / save-later on the rest; a checklist (add a property, run a billing cycle, invite an officer, preview the homeowner portal); optional obviously-fake sample data that can be wiped. If portals are in the trial, say so and allow them; if not, say that on Pricing too. | onboarding | L |
| 17 | Duplicate signup returns **“An account with this email already exists. Please log in instead.”** (exact and different-case). That lets anyone test whether an email is registered. Matching is already case-insensitive (good). **Plus-aliases are accepted** and were enough to open a second tenant for the same mailbox. | Return a neutral “Check your email” (and send a login or reset link) instead of enumerating accounts. Decide a plus-alias policy: normalize or reject `local+tag@` so one mailbox cannot open multiple trials, or keep aliases and stop treating the duplicate check as a boundary. | signup | S |
| 18 | “Request a new link” (`#resend`) on Check Your Email gives **no feedback and sends no second email**. | Send the mail, show a confirmation, and add a cooldown plus rate limit. | signup | S |

## P2 — UX polish

| # | Problem | Fix | Area | Effort |
|---|---|---|---|---|
| 19 | Register: focus does not move to the first error; empty confirm says “Passwords do not match”; the eye button drops out of the password field when it is invalid; stale red borders linger until the next submit; confirm has no eye toggle; the cookie banner covers Submit and the Log in link. (The **Please wait…** spinner did show on the second run.) | First-error focus + `scrollIntoView`; distinct empty-confirm copy; put `invalid-feedback` after the input-group; clear errors on input; eye toggle on confirm; keep the banner off the CTA. | signup | S |
| 20 | Long / plus-alias addresses wrap **mid-word** on the Check Your Email card (`signup/25-check-your-email.png`, domain suffix split across lines) and in the email field. No typo-correction path; expiry is not stated on the screen. | `overflow-wrap: anywhere` on the address. Offer “Wrong email? Change it” (don’t silently create a second tenant). State the 24-hour expiry. | signup | S |
| 21 | On `#account`, the password field is **not inside a `<form>`** and has no autocomplete (console). Password managers cannot fill it reliably. | Wrap change-password (and any other loose password inputs) in a form with the correct `autocomplete` attributes. | onboarding | S |
| 22 | Wizard step 1 validates required fields with a toast only (no inline error when the name is cleared). At 400px the step dots wrap to two rows and Save & Continue sits below the fold. | Inline errors + focus. Sticky footer for Save & Continue. Make the 10-step indicator readable on a 400px screen. | onboarding | S |
| 23 | `verify_email` took ~20s on the first run and 6–7s on the second — too slow for a link the officer just clicked. | Speed up the verify handler (provisioning work off the request if needed) so the success screen appears in a couple of seconds. | signup | M |
| 24 | Marketing mobile: cookie banner covers ~40% of the first screen; sticky header overlaps the hero badge at 390px. Lighthouse flags contrast on header “Get Started” and hero stats, heading order, and small footer tap targets. | Reposition the banner and header; fix contrast, heading order, and 44px tap targets. | marketing | S |

## P3 — SEO, performance, hygiene

| # | Problem | Fix | Area | Effort |
|---|---|---|---|---|
| 25 | `http://hoaph.site` returns **HTTP 500** (Cloudflare/Pingora) instead of redirecting to https. `www` and apex both serve 200. | 301 `http` → `https` and `www` → apex (check Cloudflare “Always Use HTTPS” / SSL mode if it is not in the repo). 301 `/index.html` → `/`. | infra | S |
| 26 | No meta description, OG/Twitter tags, canonical, JSON-LD, favicon (404), `robots.txt`, or `sitemap.xml` on any public page. Titles are not keyword-targeted. Shares in Messenger show no image. | Unique description and title per page, canonical, OG + Twitter with a 1200×630 image, favicon set, robots + sitemap, `Organization` / `SoftwareApplication` / `FAQPage` JSON-LD (no review stars unless real), Search Console. | marketing | M |
| 27 | Every anonymous marketing visit eager-loads `saas_app.js` (168 KB) + `saas_wizard.js` (119 KB) and calls `GET php/api.php?action=get_dashboard` → **401**. Images are hot-linked from Unsplash. Pricing mobile Lighthouse performance was 59 (FCP/LCP 7.3s); home was 76. | Lazy-load app JS only when register/login opens (or when a session cookie exists). Self-host and compress images. `defer` Bootstrap, cache versioned assets, enable HTTP/2 if the host allows. Target Lighthouse mobile Perf ≥ 90 on home and pricing. | marketing | M |
| 28 | No analytics or conversion events, so there is no way to tell which CTA works. A cookie banner already exists. | Add GA4 or Plausible (ask which) behind consent; events for trial, demo, Messenger, Viber, pricing slider, register open/success. | marketing | S |
| 29 | Roadmap text is rendered client-side (weak for indexing). No guides/blog for searches such as “HOA dues per sqm” or “DHSUD report format.” Home features are a long wall of cards. | Server-render roadmap copy. Compact home to ~6 outcome cards and move the full list to `/features.html`. A guides hub can wait until the product is reachable and the core SEO tags exist. | marketing | L |

## Retest after fixes

Do this in a **real browser** as well as automation. Playwright clicks hung during the second run; that may be a test artifact, not a product bug.

- [ ] Register validation (empty, bad email, short password, mismatch) still works; first error is focused; eye button stays in the field.
- [ ] ToS / Privacy must be ticked to create an account.
- [ ] Duplicate email (exact and different case) does not enumerate an existing account; plus-alias behaviour matches the chosen policy.
- [ ] Verification email is from a `hoaph.site` address, HTML + text, expiry stated. Clicking a fresh link signs the officer in without re-typing the password. Reuse still returns 409 plus a log-in shortcut. Verify is fast (a few seconds, not 20).
- [ ] `#resend` sends a second email and shows confirmation (and is rate-limited).
- [ ] Long addresses on Check Your Email do not wrap mid-word. Wrong-email path works without creating a second tenant.
- [ ] Wizard step 1: no dummy address / phone / TIN values; save returns **200** and advances; reload persists the values. A forced CSRF failure shows a human, persistent message and recovers after one retry.
- [ ] Regression: register → verify → log in → save wizard step 1, on a new trial, must pass.
- [ ] **Previously blocked — now test for the first time:** wizard steps 2–10 (skip, ToS/DPA, `launch_hoa`); properties; dues; payments; SOA; announcements; invites; guard portal; homeowner portal; linked HOAs; PayMongo checkout.
- [ ] Dashboard and Billing show the same property count and a 500 cap; a new trial with no properties shows 0, not 1 and not 999999. Trial wording is consistent. Portals match the stated trial policy.
- [ ] Marketing: `curl -I http://hoaph.site` is 301 to https (no 500); www → apex; favicon / robots / sitemap 200; no 401 `get_dashboard` on anonymous home; no Unsplash images in the product carousel; hero shows PH + price + Trial/Demo at 1440px and 390px; header does not cover the hero; homeowners page does not create an HOA account.
- [ ] Existing production tenants, `/portal`, `/guardportal`, and PayMongo still work (smoke test).
- [ ] Delete the audit tenants (below) after the retest, or list the exact rows if production data cannot be touched from the repo.

## Test data to clean up

Created Thu Nov 26, 2026 (PHT):

- Tenant **QATEST Riverside HOA** (first run, wizard never saved).
- Tenant **QATEST Lakeside HOA**, id **17**, slug `qatest-lakeside-hoa` (second run, plus-alias signup, wizard never saved).
- Client-side-only probes that should not have created tenants (confirm and delete if they did): “QATEST Probe HOA,” “QATEST Duplicate HOA” (name was truncated on-screen as “QATEST Duplicate HC”).

Do not use these tenants as a public demo. Do not print owner emails in tickets, commits, or chat.

## File index

| Path | What it is |
|---|---|
| `HOAPH_BACKLOG.md` | This consolidated backlog. |
| `CURSOR_PROMPT_hoaph_ALL.md` | Single Cursor prompt for the local `hoaph` repo (P0 first). |
| `REVIEW.md` | Marketing-surface review (read-only crawl). |
| `CURSOR_PROMPT_hoaph_marketing.md` | Marketing-only Cursor prompt (superseded by `CURSOR_PROMPT_hoaph_ALL.md` for a full pass). |
| `signup/SIGNUP_REVIEW.md` | First-run signup / onboarding review. |
| `signup/CURSOR_PROMPT_hoaph_signup_onboarding.md` | Signup prompt, including the **UPDATE (9:41 AM PH)** with the CSRF root cause. |
| `screens/` | Marketing desktop + mobile screenshots. |
| `signup/01`–`18` | First-run signup screenshots (8:19–8:25 AM). |
| `signup/19`–`29` | Second-run screenshots (9:29–9:41 AM): duplicate email, plus-alias register, resend/verify, CSRF toast. |
| `crawl.json`, `lighthouse-home-mobile.json`, `lighthouse-pricing-mobile.json`, `pages/`, `home.html`, `saas_app.js`, `saas_wizard.js` | Marketing crawl raw data and copies of public JS/HTML. |

---

## Retest after CSRF fix (Nov 26, 10:57 AM PH)

The CSRF fix works. `save_wizard` now returns 200 in about 1.9 s, all 10 steps save, and launch takes about 8 s. The instance is at `https://qatest-lakeside-hoa.hoaph.site`. Screenshots are `signup/30-` to `56-`.

### New P0
- **N1. The launched admin is unusable.** After login, every route is blank. The root URL shows "Module Disabled — has been disabled by your administrator." without naming the module.
  - Likely cause: the Features step saved the dashboard or a core module as disabled. Unconfirmed.
  - Fix: core modules must always stay enabled, and the message must name the module.
- **N2. The login screen stays up after sign-in** and the "Skip for now" password modal, until you reload. Fix: re-render the app shell after login or after the modal closes.

### New P1
- **N3.** The Review & Launch summary leaves out the address, TIN, DHSUD number and billing start date.
- **N4.** The Properties step only takes a CSV import, with no manual add and no owner field. Validation is client-only, so a negative lot_area was accepted in the preview.
- **N5.** A negative penalty rate isn't validated on the client. The server's behaviour is unknown.
- **N6.** A brand-new account gets the prompt "password not changed for 999+ days". Skip it for new accounts.
- **N7.** The "Ready to go!" banner shows before the Terms and DPA boxes are ticked.
- **N8.** The main dashboard is stale after launch and still says "Complete Setup Wizard" until you reload.
- **N9.** Contact Email on step 1 is required but no longer prefilled from the account email. The dummy address, phone and TIN are still prefilled, so the earlier item still applies.

### New P2/P3
- **N10.** The Team step's role defaults to Admin. It should default to the least-privileged role.
- **N11.** Dropdowns show wrong ordinals: "21th", "22th", "23th".
- **N12.** Wizard validation errors only show as toasts, with no inline field errors.
- **N13.** `/uploads/logo.png` returns 404, so the logo shows as broken. Ship a default logo.
- **N14.** 19 of 25 modules are on by default, while the page tells users to "Enable only the modules you need". Default to a core set instead.
- **N15.** The "Penalty Cap (%)" and "Late Fee Cap (days)" labels are confusing.
- **N16.** Billing start date defaults to January 2024. Default it to the current month.

### Still untested (blocked by N1)
- Properties, homeowners, dues, payments, SOA, announcements and reports.
- Settings, the guard portal and the homeowner portal.
- Multi-HOA features, subscription gating and the mobile admin.

### Test data added to tenant 17
- HOA identity details.
- Flat ₱800 dues, billing from Nov 2026, cutoff on the 17th.
- Officer "QATEST Treasurer" with no email.
- Property Block 5 Lot 8, 100 sqm.
