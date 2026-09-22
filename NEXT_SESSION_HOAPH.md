# Parked / resume — A1 / hoaph.site

**Last updated:** 14 Sep 2026 (auto-backup parked; readiness snapshot)

Paste this into a new Cursor chat (or `@` this file).

---

## Out of scope (still)

- Do **not** deploy to, patch, or investigate `nllbhoainc.site` / `/var/www/html`.
- Do **not** rotate platform secrets / purge git history unless asked.
- Do **not** commit unless asked.
- **Parked:** scheduled/auto HOA backup (manual Backup & Export only).

**Repo:** `C:\xampp\htdocs\hoaph`  
**Track:** hoaph.site only  
**VPS:** `root@159.198.41.23`, key `~/.ssh/vps_key`  
**Deploy:** `scripts/deploy_vps.ps1 -Scope tenant-app` (or `-Scope all`)  
**Live tenant:** `ecoverde-sierra.hoaph.site` (only provisioned tenant under `/etc/hoaph-saas/tenants/`)

---

## Readiness (honest)

**Ready for:** continued production use on ecoverde + careful second-tenant pilots.  
**Not ready for:** broad marketing as “fully hardened multi-tenant SaaS” until git remote/push, credential rotation/history purge, and second-tenant onboarding dry-run are done.

---

## Next (priority)

1. Fix `origin` remote + push (URL is still `hoaph`).
2. Credential rotation + git history purge (blocked on your access).
3. Second-tenant provision dry-run (wizard → subdomain → migrations 039–042).
4. Browser smoke on ecoverde (CSP, invoices history prefs, POS dual-write).
5. Optional later: auto-backup; invoice ledger flip (declined for now).

---

## Quick resume prompt

```
@NEXT_SESSION_HOAPH.md Fix git remote + push, or run second-tenant provision dry-run.
Do not touch nllbhoainc. Auto-backup stays parked.
```
