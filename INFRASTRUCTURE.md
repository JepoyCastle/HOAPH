# La Belle HOA — Infrastructure & Credentials

## VPS Access
- **IP**: 159.198.41.23
- **SSH**: `ssh -i ~/.ssh/vps_key root@159.198.41.23`
- **Key file**: `~/.ssh/vps_key` (local Windows machine)
- **OS**: Ubuntu (Apache2 + MySQL + PHP 8.3)

## Domains & Sites

| Domain | Path on VPS | Purpose |
|--------|-------------|---------|
| nllbhoainc.site | /var/www/html/ | **Production** — La Belle HOA admin system |
| nllbhoainc.site/portal | /var/www/html/portal/ | **Production** — Homeowner portal |
| hoaph.site | /var/www/hoaph/ | **Marketing** — SaaS proposal page |
| demo.hoaph.site | /var/www/hoaph-demo/ | **Demo** — Full system copy with separate DB |
| demo.hoaph.site/portal | /var/www/hoaph-demo/portal/ | **Demo** — Homeowner portal |

- SSL: Let's Encrypt, expires **2026-07-15** (all domains)
- Apache configs: `/etc/apache2/sites-enabled/hoaph.conf`, `hoaph-demo.conf`

## MySQL Databases

### Production: `nllbhoainc`
- **Host**: localhost
- **User**: root (no password — local only)
- **DB name**: `nllbhoainc`
- **Properties**: 451 | **Owners**: 313
- **Config**: `/var/www/html/php/config.php`

### Demo: `hoaph_demo_db`
- **Host**: localhost
- **User**: `hoaph_user`
- **Password**: `HoaPH_Dem0_3cbbfe21903652da`
- **DB name**: `hoaph_demo_db`
- **Properties**: 50 (Greenfield Heights subdivision) | **Owners**: 40
- **Config**: `/var/www/hoaph-demo/php/config.php` AND `/var/www/hoaph-demo/config.php`

## Demo Admin Accounts (all passwords: `demo123`)

| Username | Role | Name |
|----------|------|------|
| demo_admin | superadmin | Demo Administrator |
| demo_cashier | cashier | Maria Santos |
| demo_staff | staff | Juan Reyes |
| demo_guard | guard | Pedro Garcia |
| demo_auditor | auditor | Ana Cruz |
| demo_treasurer | treasurer | Rosa Mendoza |

### Demo Portal Accounts (password: `demo123`)
- roberto.delacruz, maria.santos, jose.garcia, elena.reyes, pedro.villanueva

## Demo Branding
- **HOA Name**: Greenfield Heights Homeowners Association, Inc.
- **Address**: Greenfield Heights Subdivision, Brgy. San Lucas, Lipa City, Batangas
- **Phone**: 0912-345 6789
- **Treasurer**: Maria Santos
- **Office hours**: Mon–Fri 9AM–5PM
- **Logo**: generic house icon (`cdn-icons-png.flaticon.com/512/2544/2544087.png`)
- **Email**: greenfieldhoa@example.com

## Local Development
- **Path**: `C:\xampp\htdocs\labellehoainc`
- **Stack**: XAMPP (Apache + MySQL + PHP)
- **Local URL**: http://localhost/labellehoainc/

## Deployment Commands

```powershell
# SSH into VPS
ssh -i ~/.ssh/vps_key root@159.198.41.23

# Copy file to production
scp -i ~/.ssh/vps_key <local-file> root@159.198.41.23:/var/www/html/<path>

# Copy file to demo
scp -i ~/.ssh/vps_key <local-file> root@159.198.41.23:/var/www/hoaph-demo/<path>

# Run a script on VPS
scp -i ~/.ssh/vps_key script.sh root@159.198.41.23:/tmp/script.sh
ssh -i ~/.ssh/vps_key root@159.198.41.23 "bash /tmp/script.sh; rm /tmp/script.sh"
```

## Notes
- **NEVER** modify local labellehoainc files for demo-only changes — apply directly on VPS
- Production DB has La Belle real data — demo DB has fictional Greenfield Heights data
- La Belle production site at /var/www/html/ must never be touched when working on demo
