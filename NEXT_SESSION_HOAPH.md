# Parked / resume — A1 / hoaph.site

**Last updated:** 14 Sep 2026 (parked: dual-write kept; Wave 5 committed)

Paste this into a new Cursor chat (or `@` this file).

---

## Out of scope (still)

- Do **not** deploy to, patch, or investigate `nllbhoainc.site` / `/var/www/html`.
- Do **not** rotate platform secrets / purge git history unless asked.
- Do **not** commit unless asked.

**Repo:** `C:\xampp\htdocs\hoaph`  
**Track:** hoaph.site only  
**VPS:** `root@159.198.41.23`, key `~/.ssh/vps_key`  
**Deploy:** `scripts/deploy_vps.ps1 -Scope tenant-app` (includes `app/resources`)  
**Live tenant:** `ecoverde-sierra.hoaph.site`

---

## Product decisions (14 Sep 2026)

1. **Ledger:** keep **arrears + FIFO** as source of truth; invoices stay **dual-write shadow**.
2. **No reader flip** (SOA / portal / standing stay arrears-based).
3. **Historical payments:** deferred — tenant-configurable modes planned (see recommendation in last chat). Default when built: **from-now-on** + optional **best-effort backfill** (dry-run first).
4. Parked after Wave 5 phase 3 polish.

---

## Status

`app.js` slimmed (~5.7k). Payments + properties (+ other modules) extracted. CSP **enforcing**.

**A3 Wave 5 dual-write (done):**
- `ensure_invoice_for_arrear()` on dues/penalty/fine inserts
- dues POS → `invoice_payments` (remaining on partials)
- backfill CLI/API + Invoices **Sync from Arrears**
- `041_invoice_payments_unique` on ecoverde

**Ecoverde:** 0 open unpaid/partial; UNIQUE live.

**Not started:** historical payment→invoice link modes UI; flip readers (explicitly declined for now).

---

## Resume here

1. Implement historical-payment **tenant setting** with modes (leave / best-effort / mark paid as paid without allocation).
2. Or continue A1 extracts / polish.
3. Large unrelated dirty tree may remain uncommitted (marketing/admin/docs) — triage separately.

---

## Quick resume prompt

```
@NEXT_SESSION_HOAPH.md Implement tenant historical-payment dual-write modes (default from-now-on). Keep arrears+FIFO as SoT. Deploy tenant-app. Do not touch nllbhoainc.
```
