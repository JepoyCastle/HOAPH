# HOA PH — Infrastructure runbook (no secrets)

This file is gitignored. Do **not** put passwords, API keys, or private key paths here.
Keep live credentials in `/etc/hoaph-saas/` on the VPS and a local secrets store outside the repo.

## Topology

| Host | Typical VPS path | Role |
|------|------------------|------|
| `hoaph.site` | `/var/www/hoaph/` | Marketing + SaaS auth |
| `admin.hoaph.site` | (SaaS admin vhost) | Platform admin |
| `{slug}.hoaph.site` | `/var/www/hoaph-app/` | Tenant officer/portal/guard app |
| `nllbhoainc.site` | `/var/www/html/` | La Belle production (older fork — do not blind-deploy the tenant-app tree here) |

Apache vhosts live under `/etc/apache2/sites-enabled/`. TLS is Let's Encrypt.

## Databases

- SaaS control plane: `hoaph_saas_db` (credentials in `/etc/hoaph-saas/config.php`)
- Each tenant: `hoaph_{slug}_db` (credentials in `/etc/hoaph-saas/tenants/`)
- La Belle production DB is **not** the SaaS tenant-app schema; treat it as a separate codebase.

Never document production passwords in git.

## Local development

- Path: `C:\xampp\htdocs\hoaph`
- Stack: XAMPP (Apache + MySQL + PHP 8.x)
- URLs: `http://localhost/hoaph/` (marketing), `http://localhost/hoaph/app/` (tenant app)

## Deploy notes

- Prefer a file map + smoke test over ad-hoc SCP of random modules.
- Never modify `/var/www/html/` (La Belle) when working on SaaS or tenant-app.
- After pulling tenant-app changes, apply pending SQL migrations with `scripts/apply_pending_migrations.sh` on the VPS.

## Related

- `MASTER_ARCHITECTURE.md` — product architecture
- `AUDIT_REMEDIATION_STATUS.md` — security remediation log
