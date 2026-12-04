# Provisioning a new HOA: how it works and how to fix it (HOAPH-23)

This file is documentation. It is not deployed.

## How it works

Creating an HOA (database, schema import, config file, uploads folder, TLS certificate name) takes 6 to 20 seconds. It used to run inside the `verify_email` request. It now runs in a background worker.

1. The officer clicks the verification link. `verify_email` marks the token used (atomically), marks the email verified, sets the tenant to `pending_provisioning` (stage `queued`), starts the worker for that tenant **without waiting for it**, and answers. This takes well under a second.
2. The worker (`php/cron_provision.php`, runs as `www-data`) provisions the tenant and sets it `active`.
3. The dashboard shows a progress card and polls `get_provision_status` every 3 s (every 10 s after 3 minutes) until the HOA is ready. That endpoint does one indexed query, opens no tenant database and never touches the CSRF token.
4. **Safety net:** `hoaph-provision.timer` starts the same worker every minute, so a tenant is never stranded if the hand-off in step 1 is lost (Apache restart, crash). A global lock (`GET_LOCK('hoaph_provision_worker')`) means only one worker runs at a time, so the two never collide, and a per-tenant lock (`hoaph_provision_<id>`) stops two runs on one tenant.

A run is safe to repeat. It reuses the tenant's database password, writes the config atomically, recreates a *never-live* tenant's database if an earlier import stopped half-way (the schema dump has no `DROP TABLE`), checks the table count after the import, adds the certificate name last, and goes live with `UPDATE ... WHERE status = 'pending_provisioning'` so it can never revive a cancelled or deleted tenant or extend a trial.

## Where to look

| What | Where |
| --- | --- |
| Worker log | `/var/log/hoaph-saas/provision.log` (rotated weekly, 8 kept) |
| Timer runs | `journalctl -u hoaph-provision -n 50` |
| Is the timer on? | `systemctl list-timers hoaph-provision.timer` |
| Certificate helper log | `/var/log/hoaph-tenant-cert.log` |
| PHP errors | `/var/log/apache2/hoaph-error.log` |

If the timer is not running, every new sign-up stays pending after the first minute. Check `systemctl list-timers` after any deploy.

## State columns (`saas_tenants`, platform database)

| Column | Meaning |
| --- | --- |
| `provision_attempts` | runs started (0 = never). **5 = parked**: the worker no longer picks it up |
| `provision_stage` | `queued`, `starting`, `database`, `schema`, `config`, `certificate`, `finishing`, `done`, `failed`, `aborted` |
| `provision_next_attempt_at` | earliest time the worker may try again (a 10-minute lease while a run is in progress, then 2 / 10 / 30 / 60 / 120 minutes after each failure) |
| `provision_last_error` | latest failure, secrets redacted, max 500 characters |
| `provision_import_done_at` | the schema import finished, so a retry never imports twice |
| `provisioned_at` | when it first went live |

The browser is only ever told `ready`, `working`, `retrying`, `failed` and the stage name, never error text.

## Common jobs (platform database `hoaph_saas_db`)

See what is waiting:

```sql
SELECT id, slug, provision_attempts, provision_stage, provision_next_attempt_at, provision_last_error
FROM saas_tenants WHERE status = 'pending_provisioning';
```

Retry a parked or backed-off tenant now (after fixing the cause):

```sql
UPDATE saas_tenants SET provision_attempts = 0, provision_next_attempt_at = NULL WHERE id = <ID>;
```

Run the worker by hand (it refuses to run as anyone but `www-data`):

```bash
sudo -u www-data php /var/www/hoaph/php/cron_provision.php --dry-run                 # list the next tenant, change nothing
sudo -u www-data php /var/www/hoaph/php/cron_provision.php --tenant=<ID> --wait-lock  # provision one tenant
```

Alerts: the platform team (`admin_email`, falling back to the support address) is emailed on the 3rd failed attempt and once more when a tenant is parked. The email carries the tenant id, address, stage and the redacted error, never a secret.

## Certificate capacity (the real scaling limit)

Every tenant host is added to **one** shared certificate (`/etc/letsencrypt/live/hoaph.site`), which also carries the apex, `www` and `admin`. `ensure-tenant-cert` refuses to grow it past 100 names (exit 3), so the platform tops out around 96 HOAs, **including abandoned and test sign-ups, and deleting a tenant never removes its name**. Each sign-up also uses one Let's Encrypt order (limits: 50 new certificates per registered domain per week, 5 failed validations per host per hour; the retry backoff stays inside the second). Every slug is public in Certificate Transparency logs. Renewal re-validates every name over HTTP, so one failing name blocks renewal for all of them.

The structural fix is a wildcard certificate (`*.hoaph.site` + `hoaph.site`) issued by DNS-01. It removes the per-tenant step, the 100-name cap, the per-signup order and the slug exposure. With DNS at Namecheap this needs a DNS-API-capable path (certbot DNS plugin or acme.sh with the Namecheap API). It is not part of HOAPH-23; decide it before marketing the per-property pricing widely.

## Things that behave differently now

- An admin who sets a tenant's status to `pending_provisioning` in the console now starts real provisioning within a minute (certificate included). Reset `provision_attempts` yourself if you do that.
- `pt_mark_email_verified` (admin console) still leaves a tenant in `pending_verification`; moving it to `pending_provisioning` is a follow-up.
- Deleting an account while its HOA is being provisioned is refused for a minute (it takes the same per-tenant lock).
- A re-run never extends a trial: `trial_ends_at = COALESCE(trial_ends_at, ...)`.

## Rollback

`systemctl disable --now hoaph-provision.timer`, then restore `php/`, `js/`, `index.html` and `.htaccess` from the deploy backup (`ROLLBACK.sh` in the backup folder). The new columns are additive; keep them, or run `migrations/rollback_046_saas_async_provisioning.sql`. Tenants waiting in `pending_provisioning` are then provisioned by the old inline path the next time they open the dashboard.

## The schema seed is the demo HOA (HOAPH-15)

`/opt/hoaph-saas/provisioning/schema.sql` (server only, 100+ tables) is regenerated from the demo database by
`scripts/_regen_schema.sh`, so every new tenant database starts with the demo's own settings and catalog rows.
Two layers keep that from leaking into a real HOA, both in `provision_tenant_run` (first schema import only):

1. The identity block (company name, contact email, address, phone, TIN, logo, billing start) is set or blanked.
2. `saas_neutralize_tenant_seed()` (`php/modules/saas_auth.php`) clears everything else that would be wrong: the
   demo SMTP (host, user, password), the demo dues and membership rates (settings and catalog), the invoice counter,
   the 1500-property cap, `setup_wizard_completed`, the Terms version and the stray `test` product. Every change is
   guarded by "the value is still exactly the demo value", so a re-run, or anything an officer typed, is never touched.

If the demo database gains a new demo-only value, add it to `saas_neutralize_tenant_seed()` and to
`tests/test_onboarding_seed.php`; regenerating the dump does not remove it by itself. Tenants provisioned before this
change still hold the old seed. `hoaph_smtp_is_placeholder()` (`app/php/modules/email.php`) makes the demo SMTP values
count as "no own mail server", so those tenants fall back to the platform mailbox too.

## The setup wizard is optional (HOAPH-16)

`app/php/tenant_resolver.php` no longer looks at `saas_tenants.wizard_completed`: a provisioned tenant is open to its
officer straight away (the first superadmin is created at provisioning) and the wizard is "Finish setup (optional)".
Each saved step stamps `wizard_step_N_completed_at` in the HOA's `settings`; `get_wizard` resumes at the step after the
furthest one saved. The trial lock still applies either way.
