# Parked / resume — A1 / hoaph.site

**Last updated:** 14 Sep 2026 (items 1–4 shipped locally; apply 042 on VPS)

Paste this into a new Cursor chat (or `@` this file).

---

## Out of scope (still)

- Do **not** deploy to, patch, or investigate `nllbhoainc.site` / `/var/www/html`.
- Do **not** rotate platform secrets / purge git history unless asked.
- Do **not** commit unless asked.

**Repo:** `C:\xampp\htdocs\hoaph`  
**Track:** hoaph.site only  
**VPS:** `root@159.198.41.23`, key `~/.ssh/vps_key`  
**Deploy:** `scripts/deploy_vps.ps1 -Scope tenant-app`  
**Live tenant:** `ecoverde-sierra.hoaph.site`

---

## Git

- Branch: `security/phase-0-containment`
- **Push blocked:** `origin` URL is literally `hoaph`. Fix remote + auth, then push.
- Apply on VPS: `migrations/042_runtime_ddl_tables.sql` (+ 039/041 if pending).

---

## Done this pass

1. Untracked A1 modules committed
2. Dirty-tree triage commits
3. DOMPurify vendor; Phase 5B aging set-based; migration 042 + no runtime DDL
4. Invoice history radios in Settings → Billing

---

## Quick resume prompt

```
@NEXT_SESSION_HOAPH.md Fix git remote + push. Confirm migration 042 on ecoverde.
Deploy tenant-app. Do not touch nllbhoainc.
```
