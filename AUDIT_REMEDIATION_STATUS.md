# HOA System — Audit & Remediation Status

_Snapshot: 2026-07-01. Companion to [SECURITY_AUDIT.md](SECURITY_AUDIT.md) and [REMEDIATION_PLAN.md](REMEDIATION_PLAN.md)._

---

## ✅ DONE

| Item | Detail |
|---|---|
| Full security audit | 44-agent, 5-track audit → 75 verified findings (8 Critical, 23 High, 29 Medium, 14 Low, 1 Info). See [SECURITY_AUDIT.md](SECURITY_AUDIT.md). |
| Remediation plan | 8-phase, dependency-ordered plan with gates. See [REMEDIATION_PLAN.md](REMEDIATION_PLAN.md). |
| Protective backup | Full working tree archived → `c:\xampp\hoaph_working_backup_20260701_092930.tgz` (102 MB, 616 files). |
| Secrets quarantined | Leaked live credentials copied off-web-root, out of git → `c:\xampp\hoaph_secrets_quarantine\LEAKED_SECRETS_ROTATE_ME.txt`. |
| Phase 0 web hardening (files) | `.htaccess` (root + `temp/`, `backups/`, `migrations/`, `scripts/`), secret-scanning pre-commit hook, `.gitleaks.toml`. **Local filesystem only.** |
| Parity check tooling | Read-only [scripts/verify_parity.sh](scripts/verify_parity.sh) — local vs live VPS, EOL-normalized checksums. |
| Local↔Live parity measured | See table below. **Key result: local has drifted from live in ~59 files.** |

## 🚀 DEPLOYED TO PRODUCTION (2026-07-01)

Deploy method: SCP + atomic swap (backup → replace preserving perms → HTTPS smoke test → auto-rollback on 500). Deploys are file-based (independent of the broken local git).

| Target | What | Verified |
|---|---|---|
| `*.hoaph.site` — tenant app (`/var/www/hoaph-app`) | **C1** gate fix (`api.php`) + **C2** `save_user` guard (`users.php`) + **Phase 0** `.htaccess` (merged) | `get_settings` HTTP 200, `config.php` 403, `.htaccess` 403, C1/C2 markers present. Rollback point: `.bak.20260701022517` |
| `hoaph.site` — SaaS/marketing (`/var/www/hoaph`) | **Phase 0** `.htaccess` (created; none existed) | root 200, `config.php` 403, `.htaccess` 403 |
| `*.hoaph.site` — tenant app | **Phase 2A**: HSTS header; `tenant_resolver` fail-closed (503 on registry outage); OTP throttle+lockout+constant-time (2FA brute-force fix) | get_settings 200, root 200, bad-login 401, HSTS header present. Rollback: `.bak.20260701032642` |

| `*.hoaph.site` — tenant app | **Phase 2B**: 🚑 restored the DOWN resident portal (`portal_api.php` required `calculations.php` at wrong path → fatal on every request); H4 fix (`new_features.php` concern fns); `display_errors=0`+`log_errors` (H5); hardened portal/guard session cookies HttpOnly/SameSite/Secure (H2 mitigation); HSTS+Referrer-Policy | api 200, **portal login now 401 (was 500 site-wide)**, guard 401. Rollback: `.bak.20260701034205` |

Note (Phase 2 re-validation): **session fixation was already fixed** in live code (`complete_login` calls `session_regenerate_id(true)`) — dropped from scope.

🔴 **Incidental discovery (fixed):** the resident portal (`*.hoaph.site/portal/`) was returning HTTP 500 on **every** request in production due to `portal_api.php` requiring `/calculations.php` (the file had moved to `/modules/calculations.php`). Fixed as part of Phase 2B.

**Phase 3A (financial integrity) — deployed:** H6 `handle_apply_payment_to_invoice` now caps `amount_applied` to `min(invoice balance, unallocated payment)` (blocks over-application + double-crediting; validated on live data — ₱99M rejected). H8 `handle_delete_payment` now reverses `invoice_payments` and recomputes affected invoices (was orphaning rows + leaving stale "paid" invoices). Rollback: `.bak.20260701040323`.

**Phase 3B (booking concurrency) — deployed:** H9 — both admin (`bookings.php`) and portal (`portal_api.php submit_booking`) wrap the availability check + insert in a per-amenity MySQL named lock (`GET_LOCK`), closing the TOCTOU double-booking race. Rollback: `.bak.20260701040724`.

**Phase 3C (bond refunds) — deployed:** H7 — `handle_process_refund` now subtracts prior **forfeitures** (as well as prior refunds and the non-refundable fee) from the max refundable, preventing forfeited bond funds from being paid out a second time. Rollback: `.bak.20260701040927`.

✅ **Phase 3 complete** — all four High financial findings (H6/H7/H8/H9) fixed + deployed.

**Phase 5A (DB indexes, H12) — applied to production:** migration 005 created **zero** indexes — it used `ADD INDEX IF NOT EXISTS` (MariaDB-only; invalid on this MySQL 8.0.46 → errors on statement 1) and referenced non-existent columns. Rewrote as idempotent, MySQL-8-safe `migrations/038_performance_indexes.sql` (procedure + error-tolerant handler, correct columns) and applied via `scripts/apply_perf_indexes.php` (type-aware, multi-tenant): **~91 indexes created across 4 tenant DBs** (demo, elizabeth, nuvista_la_bubu, test), idempotent. `hoaph_verify_hoa` skipped — its config DB credential was invalid (`Access denied`). **Decommissioned 14 Sep 2026** (DB/user/config already absent on VPS; one-shot scripts no longer reference it). Added the audit's recommended `arrears(property_id,type,status)` FIFO index and a `bookings(amenity,start_time)` index supporting the H9 conflict check.

⚠️ **Phase 5B (N+1 reports, H13/H14) — deferred:** delinquency standing-history and A/R-aging run per-row queries. Now substantially mitigated by the new indexes; a set-based rewrite risks altering financial-report output and needs careful before/after validation — recommended as a lower-priority follow-up rather than a rushed live change.

**Phase 4 (Stored XSS) — deployed:** H11 fixed — resident-submitted booking `title`/`remarks` were rendered raw in the STAFF app (`app.js` ~19714/19739) → resident→staff stored XSS; now escaped via the app's existing `sanitizeHTML()`. Also sanitized vehicle plate + refund/payment notes (defense-in-depth). Deploy gate: deployed `app.js` md5 == locally `node --check`-validated file (byte-identical), app.js + index serve 200. The app already uses `sanitizeHTML()` broadly.

⚠️ **Phase 4 remaining:** announcement **rich-HTML** display (`app.js` ~4689) renders admin-authored TinyMCE HTML raw — proper fix needs a DOMPurify sanitize (add the library); deferred (admin-authored, lower risk). A full sweep of the 450 `innerHTML` sinks is a larger follow-up; the resident-controlled High is fixed.

⚠️ **VERIFY IN BROWSER:** the `app.js` change can't be browser-tested from here — please confirm the staff app loads and booking details render correctly on a tenant (e.g. `demo.hoaph.site`).

**Phase 6 (UI/UX) — deployed:** (1) Double-submit guard — a global submit listener now disables the submit control on any form submission (failsafe re-enable), preventing rapid double-clicks from firing duplicate actions (e.g. a double payment/refund) across the tenant app. (2) H17 — added a mobile hamburger toggle for the platform-admin sidebar (`admin_app.js`); the `.sidebar.show` CSS existed but had no trigger. Deploy gate: both files md5 == locally `node --check`-validated; tenant app.js + index serve 200 (admin is IP-locked, md5-gated). Browser-verify the admin nav on a phone + a double-click on a payment form.

**Phase 7 (partial) — deployed/committed:**
- **CSP report-only — deployed:** `Content-Security-Policy-Report-Only` added to `app/index.php` (the SPA HTML shell — where it actually observes), `security_headers.php`, `portal_api.php`, `guard_api.php`. Observe-only (blocks nothing); policy reflects real runtime (cdnjs/jsdelivr CDNs, inline scripts/styles). Verified live: header present, app 200. **Next:** watch the browser console for `[Report Only]` violations across app/portal/guard, fold any into the policy, then rename to enforcing `Content-Security-Policy`.
- **CI secret-scanning — committed:** `.github/workflows/security-scan.yml` (gitleaks on push/PR using `.gitleaks.toml`, + PHP 8.2 lint). Prevents secret recurrence.

## 📦 Prepared but NOT deployed (handoff — need validation/coordination/your access)
Ready-to-apply specs saved to `c:\xampp\hoaph_secrets_quarantine\PENDING_handoff_specs.md`; N+1 rewrite saved as `PENDING_phase5b_nplus1.patch`.
- **N+1 report rewrites (H13/H14)** — set-based rewrites of delinquency standing-history + A/R aging/P&L/Balance-Sheet were prepared (patch saved) but **reverted from deploy**: they change financial calculations and need before/after numeric-equivalence validation on a real tenant DB copy first.
- **DOMPurify (Phase 4 tail)** — sanitize announcement rich-HTML via a pinned+SRI DOMPurify CDN tag; medium risk (new runtime dependency) — verify render in browser before deploy.
- **UX/a11y tail** — convert remaining native `prompt()/confirm()` to the app's existing `App.notify` modal helper + add `aria-label`s to icon-only buttons (exact anchors in the spec doc).
- **Least-privilege DB user (Phase 7)** — HIGH risk / **blocked**: 4 runtime-DDL hot paths (guard-rate-limit table, letter templates, remember-me, etc.) must be migrated to pre-created tables first; grant must ship atomically with those code changes.
- **Env-based secrets** — pair with the credential rotation.

## 🔴 Still yours (external access required)
1. **Rotate** the leaked PayMongo/DB/Gmail credentials (values in `hoaph_secrets_quarantine\`). → then I run `git filter-repo` history purge.
2. **Browser-verify** the deployed SPA changes (Phase 4/6) + watch CSP console reports.
3. **`hoaph_verify_hoa`** — decommissioned (orphan test tenant; no VPS remnants as of 14 Sep 2026).

**Verify yourself:** at a **tenant** subdomain (e.g. `demo.hoaph.site`), log in as non-admin (POS still works, user-mgmt/delete denied) and as admin (cannot promote to superadmin). `admin.hoaph.site` is IP-locked to `136.158.78.0/24` (pre-existing control).

## ⛔ NOT patched — needs a dedicated pass
- **`nllbhoainc.site` (`/var/www/html`)** — a **live** production HOA on an **older, divergent codebase** (different `api.php`, no `users.php` module). Almost certainly carries a variant of the C1/C2 flaws but must be fixed against its own code, not the tenant-app baseline. **Do not blind-deploy to it.**

## 🔄 IN PROGRESS / PARKED

| Item | Status |
|---|---|
| Phase 0 git hygiene | Untracking `temp/` + PII and `.gitignore` hardening were staged earlier but **reverted when the git tree reset**. Parked pending git recovery. |
| Credential rotation (your item #1) | You'll do later; values preserved in the quarantine file. |

## ✅ RESOLVED — git recovery & drift reconciliation (2026-07-01)

- **Local ⇄ Live drift** reconciled **live-wins**: pulled live docroots down so local mirrors production, then layered Phase 0/1 fixes on top.
- **Git rebaselined**: clean commit `95f824a` on `security/phase-0-containment`; **429 files** tracked (was a partial/broken 244), working tree clean, no secrets tracked, boot-dependency files restored.

### Remaining git follow-ups (tied to credential rotation)
- **`main` still points at the old partial commit** `4f2d230` — fast-forward it to the baseline when ready.
- **Prior history still contains secrets** (commits before the baseline) — needs `git filter-repo` purge **after** rotation, before any push.
- **`origin` remote is invalid** (`hoaph`) — re-point to the real remote only after history purge + rotation.

## 📋 Local vs Live parity (read-only, EOL-normalized)

| Area | Local | Live | Identical | **Differ** | Only-local | Only-live |
|---|---|---|---|---|---|---|
| Tenant app — `app/php` | 89 | 89 | 48 | **41** | 0 | 0 |
| Tenant app — `app/js` | 21 | 21 | 15 | **6** | 0 | 0 |
| Tenant app — `app/css` | 16 | 16 | 16 | 0 | 0 | 0 |
| SaaS — `php` | 11 | 11 | 7 | **4** | 0 | 0 |
| SaaS — `js` | 3 | 3 | 0 | **3** | 0 | 0 |
| SaaS — `admin` | 9 | 8 | 3 | **5** | 1 | 0 |

- **Nothing exists on live that's missing locally** (no "only-live") — so overwriting live would not silently drop a live-only file.
- **One local-only file:** `admin/php/modules/platform_admins.php` (exists locally, not deployed).
- **Notable for Phase 1:** `app/php/api.php` **differs** (C1 target) → must be fixed against the live version. `app/php/modules/users.php` is **identical** (C2 target) → safe to edit locally.

## 🗺️ REMAINING ROADMAP

1. **Reconcile local ⇄ live** (decision needed — see below), then re-establish a clean git baseline + remote.
2. **Deploy Phase 0** — note: web hardening (`.htaccess`) is **not** in `deploy_vps.ps1`'s file map; it must be placed in the VPS docroots or the Apache vhost separately.
3. **Phase 1** — Critical authorization (C1 `api.php` gate, C2 `save_user`).
4. **Phases 2–7** per [REMEDIATION_PLAN.md](REMEDIATION_PLAN.md): auth/session hardening → financial integrity → XSS → DB/perf → UI/UX → deployment hardening.

## ❓ Decision required to proceed

How should we reconcile the local ⇄ live drift, given the VPS is source of truth but local had uncommitted edits?
- **(A)** Pull the live files down to local (live wins), establish that as the git baseline, then apply fixes on top. *Discards local divergence (backed up).*
- **(B)** Treat local as newer, diff each file live-vs-local, and deploy local (local wins). *Risks reverting any live hotfixes.*
- **(C)** File-by-file 3-way review of the ~59 differing files before deciding. *Safest, slower.*
