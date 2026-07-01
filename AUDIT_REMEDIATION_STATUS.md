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

**Verify yourself:** at a **tenant** subdomain (e.g. `demo.hoaph.site`), log in as non-admin (POS still works, user-mgmt/delete denied) and as admin (cannot promote to superadmin). `admin.hoaph.site` is IP-locked to `136.158.78.0/24` (pre-existing control).

## ⛔ NOT patched — needs a dedicated pass
- **`nllbhoainc.site` (`/var/www/html`)** — a **live** production HOA on an **older, divergent codebase** (different `api.php`, no `users.php` module). Almost certainly carries a variant of the C1/C2 flaws but must be fixed against its own code, not the tenant-app baseline. **Do not blind-deploy to it.**

## 🔄 IN PROGRESS / PARKED

| Item | Status |
|---|---|
| Phase 0 git hygiene | Untracking `temp/` + PII and `.gitignore` hardening were staged earlier but **reverted when the git tree reset**. Parked pending git recovery. |
| Credential rotation (your item #1) | You'll do later; values preserved in the quarantine file. |

## ⛔ BLOCKED — needs your decision

| Blocker | Why it matters |
|---|---|
| **Git repository is broken** | HEAD is a partial 244-file tree missing files it depends on; ~320 real files untracked; empty reflog; `origin` points to an invalid URL (`hoaph`). The real app exists only as the on-disk working tree (safely backed up). |
| **Local ⇄ Live have diverged (~59 files)** | You designated the **VPS as source of truth**, but at session start these same files were locally *modified* (uncommitted) — so we can't assume which side is newer. **Deploying local now could clobber live; overwriting local with live could destroy your in-progress work.** This must be reconciled before Phase 1 edits or any deploy. |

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
