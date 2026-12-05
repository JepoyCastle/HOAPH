# HOA PH backlog: Batch 4 (marketing) status, PARKED 2026-12-05

Parked on the owner's instruction (spending limit); revisit next month (about January 2027). Two items are finished. **#26 (SEO) was deployed the same day (section 1)**; the Facebook kit is a local draft only. The repo is still not pushed (public).

## 1. Done (committed, not deployed)

| Item | Commit | What it is |
|---|---|---|
| **#26** search and share metadata | `9fac6bf` | Unique title and description per page, canonical, favicon set, theme colour, Open Graph and Twitter card with a 1200x630 share image, JSON-LD (Organization, WebSite, SoftwareApplication with the 5.00 PHP offer on the home page; FAQPage built from each page's own visible accordion; no ratings or reviews), `robots.txt`, `sitemap.xml`. `status.html` is noindex and out of the sitemap. `scripts/build_seo.py` writes the head block (idempotent, `--check`); `tests/test_seo_meta.php` (497 checks) guards it. `test_pricing_copy` (54) and `e2e_signup_ui` (34) still pass. |
| **Batch 5 draft kit** | `61e1bc7` | `docs/FACEBOOK_PAGE_KIT.md` plus `img/social/` profile (720x720) and cover (1640x624). Nothing created or posted; every Page URL, username, mailbox and phone is a placeholder. |

**Deployed 2026-12-05 (after the owner asked "deploy what's done"):** commit `63d23b8` first let `scripts/deploy_vps.ps1 -Files` ship `img/` (root `favicon.ico`, `robots.txt`, `sitemap.xml` were already allowed). Four backed-up batches, every smoke check passed:

| Label | Backup folder (`/root/deploy-backups/`) | Files |
|---|---|---|
| HOAPH-B4-1 | `HOAPH-B4-1-20261205093814` | `favicon.ico`, `robots.txt`, `sitemap.xml`, `img/og/hoaph-og-default.png`, `img/brand/*` (6 icons) |
| HOAPH-B4-2 | `HOAPH-B4-2-20261205093940` | `index.html`, `pricing.html`, `boards.html`, `homeowners.html` |
| HOAPH-B4-3 | `HOAPH-B4-3-20261205094019` | `about`, `mission`, `roadmap`, `developers`, `careers` |
| HOAPH-B4-4 | `HOAPH-B4-4-20261205094059` | `contact`, `privacy`, `terms`, `cookies`, `status` |

Live evidence: favicon, robots, sitemap, share image and icons all 200 with the right content types; all 14 pages are byte-identical to the local files (hash compare), each with its canonical URL and JSON-LD, and `status.html` is `noindex,follow`; `www` and `/index.html` still 301 to the canonical URL; `scripts/check_canonical_urls.sh` 20/20; the tenant sites, `php/api.php` (401 as before) and PHPMailer unchanged; no leftover `.__new` files. Not verified: Facebook's own card preview (needs the owner, below).

**Owner steps still open:**
1. Ask Facebook's Sharing Debugger to re-scrape https://hoaph.site/ so the share card shows.
2. Submit https://hoaph.site/sitemap.xml in Google Search Console.
3. After any marketing copy change, re-run `python scripts/build_seo.py` (FAQ JSON-LD comes from the accordions) and `php tests/test_seo_meta.php`.

## 2. Parked (not started or only scoped)

| Backlog | Item | Notes gathered so far |
|---|---|---|
| #3 | Replace the Unsplash stock photos with real-UI screenshots, add a demo video | The home showcase has 7 Unsplash cards; 8 other pages hot-link Unsplash in their rail. Decision made: real app, fake data. A local recipe was started (section 4). Video stays `{{PLACEHOLDER: video URL}}` |
| #4 | PH-specific hero, Start trial + Book a 20-min demo, micro-copy | The backlog's "349" hero text is obsolete: the hero already says 5 pesos per property per month. Still generic H1, "Production-Ready & Actively Deployed" badge, "56+ / 43+" stat counts. Do not promise "free Excel migration" or "Data Privacy Act-compliant" without verification |
| #5 | Proof strip, case study, quotes | Hidden slots only; never invented. Needs real HOA names (with permission), lot counts, quotes |
| #6 | Trust and contact layer | Only the public Gmail address today. Slots for Messenger, Viber, mobile, domain email, city, registration line, booking link, founder photo (hidden until filled) |
| #7 | `/property-managers.html` | Describe only what the code does (linked HOAs: request flow, max 5, per-HOA billing). Verify whether one login can switch HOAs and that there is no consolidated view before writing a word |
| #8 | Overclaims and feature counts | Counts disagree across pages (56+/43+, 67/56, 9, "Eight"). `boards.html` says "DHSUD-compliant financial reporting" and "9 management modules"; `roadmap.html` says "Updated April 2026" and renders client-side. Home FAQ claims to verify: "setup takes 3-5 business days ... we handle the data migration" (sign-up is self-serve now) and "daily backups". Fix "QR gate passes" wording; homeowners page must not create an HOA account |
| #9 | FAQ answers and `/security.html` | DPA/NPC, board turnover, GCash/Maya (proof upload today, gateway on the roadmap), Tagalog support, DHSUD/RA 9904; security page with HOA as PIC and HOA PH as PIP, isolation, backups, DPO, `{{PLACEHOLDER: NPC registration}}` |
| #10 | `/switch-from-excel.html` and a printable board pitch kit | Use the real CSV templates from the import module; the old SWITCH2HOAPH promo is gone, so do not mention it |
| #24 | Mobile polish | At 390px the cookie banner covers about a third of the first screen (and a large part of the hero at 1440). The header-over-badge overlap did not reproduce locally. Contrast, heading order and 44px tap targets still to audit |
| #27 | Performance | `index.html` eagerly loads `saas_wizard.js` (119 KB) and `saas_app.js` (168 KB) and calls `get_dashboard` (401) on every visit; the other pages do not. Lazy-load must keep emailed hash links working (verify, reset, confirm email). Self-host and compress images; Lighthouse mobile at least 90 |
| #28 | Plausible analytics | Decision made: Plausible, behind consent. The banner today only offers "Essential only" / "Accept all" about a remember-me cookie, so its copy must add analytics, and `privacy.html` / `cookies.html` must name Plausible in the same deploy. Events: trial, demo, Messenger, Viber, pricing slider, register open/success. Needs a Plausible site for hoaph.site (or a self-host URL) |
| #29 | Roadmap server-rendered, compact home (about 6 outcome cards), `/features.html` | The home features section is a long wall of cards (about 9 groups). Group by outcome: collect dues, know who owes, communicate, run the community, stay compliant, control access |
| Batch 5 | Facebook Page and Messenger | Queued behind Batch 4. Owner said "do it all, including posting"; I still cannot sign in to Facebook for you and will not publish anything without your OK on each post. No Page exists yet. See `docs/FACEBOOK_PAGE_KIT.md` |

## 3. Decisions already made (do not ask again)

Analytics: Plausible behind consent. Screenshots: the real app with obviously fake data (not drawn mockups). Batch 5 is in the line-up after Batch 4. No Facebook Page exists yet, so links are placeholders. Placeholders are never shown to visitors: hidden slots until filled.

## 4. Unreviewed leftovers from the stopped research agents

The three research agents (marketing fact sheet, JS and consent audit, screenshot feasibility) were stopped at your request before reporting, so their findings are lost and should be re-run. Treat everything they left as unreviewed.
- The screenshot agent got a local run working: a scratch database `hoaph_shots_demo_db` in local XAMPP MariaDB, and scripts and proof images under the session scratchpad folder `shots_study` (`capture.js`, `mkadmin.php`, `clone.sql`, `out/` with a dashboard proof, two desktop contact sheets and a statement PDF). The scratchpad can be cleared by a reboot; rebuild if it is gone. Review the scripts and scan the screenshots for real data before using any of it. Its local PHP server on port 8099 has been stopped.
- Nothing from that work is in the repo.

## 5. Placeholders still owed by the owner

Booking URL for demos, demo video URL, proof (HOA names with permission, lot counts, officer quotes), domain email, Messenger/Viber/mobile numbers, city, registration line, founder photo, NPC registration and DPO details, Facebook Page URL and username, Plausible site or script URL.

## 6. Suggested order next month

1. (#26 is already live.) 2. Re-run the fact-sheet research (claims the code supports; linked-HOA behaviour; security facts). 3. Lazy-load plus consent-gated Plausible plus banner fix (#27, #28, #24). 4. Hero, outcome cards and `/features.html` (#4, #8, #29). 5. Screenshots and showcase swap (#3). 6. New pages (#7, #9, #10). 7. Batch 5.

## 7. Clock and blockers (unchanged)

ecoverde-sierra locks on 2026-12-08 12:51 PHT and tribal-software-philippines at 18:24 PHT unless they subscribe. Still open: repo Private then push, `.env` for logged-in live checks, email provider and DMARC, legal read of the Terms and Privacy changes.
