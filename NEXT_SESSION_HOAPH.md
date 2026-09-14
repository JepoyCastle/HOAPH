# Parked / resume — A1 / hoaph.site

**Last updated:** 14 Sep 2026 (invoice history preference UI live)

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

## Product decisions

1. **Ledger:** arrears + FIFO = SoT; invoices = dual-write shadow (no reader flip).
2. **Historical payments:** tenant chooses on **Invoices** page:
   - `from_now_on` (default / recommended)
   - `leave_as_is`
   - `backfill` (preview + apply best-effort FIFO links)
3. Setting keys: `invoice_history_mode`, `invoice_history_backfill_at`

---

## Resume here

1. Commit invoice-history preference if desired.
2. Optional: surface same radios in Settings → Billing.
3. Triage remaining uncommitted marketing/admin dirty tree.

---

## Quick resume prompt

```
@NEXT_SESSION_HOAPH.md Commit invoice history preference if asked; otherwise park.
Deploy tenant-app. Do not touch nllbhoainc.
```
