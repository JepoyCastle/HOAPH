#!/bin/bash
# Apply HOA PH tenant wildcard vhost and retire demo.hoaph.site.
# Does not touch /var/www/html (nllbhoainc.site).
set -euo pipefail

STAMP="$(date +%Y%m%d%H%M%S)"
BACKUP="/root/hoaph-wave1-backup-${STAMP}"
mkdir -p "$BACKUP"

echo "== backup demo apache + tenant config =="
for f in /etc/apache2/sites-available/hoaph-demo.conf /etc/apache2/sites-available/hoaph-demo-le-ssl.conf; do
  if [ -f "$f" ]; then
    cp -a "$f" "$BACKUP/"
  fi
done
if [ -f /etc/hoaph-saas/tenants/hoaph_demo.php ]; then
  cp -a /etc/hoaph-saas/tenants/hoaph_demo.php "$BACKUP/"
fi

echo "== install wildcard vhosts =="
install -m 644 /tmp/hoaph-wildcard.conf /etc/apache2/sites-available/hoaph-wildcard.conf
install -m 644 /tmp/hoaph-wildcard-ssl.conf /etc/apache2/sites-available/hoaph-wildcard-ssl.conf
sed -i 's/\r$//' /etc/apache2/sites-available/hoaph-wildcard.conf /etc/apache2/sites-available/hoaph-wildcard-ssl.conf

a2enmod ssl rewrite headers dir >/dev/null
a2ensite hoaph-wildcard.conf >/dev/null
a2ensite hoaph-wildcard-ssl.conf >/dev/null
a2dissite hoaph-demo.conf >/dev/null 2>&1 || true
a2dissite hoaph-demo-le-ssl.conf >/dev/null 2>&1 || true
rm -f /etc/apache2/sites-available/hoaph-demo.conf /etc/apache2/sites-available/hoaph-demo-le-ssl.conf

echo "== tenant app libs + portal shells =="
mkdir -p /var/www/hoaph-app/php
ARCHIVE="/var/www/hoaph/_legacy_archives/hoaph-demo_after_shared_cutover_20260419223241"
if [ ! -d /var/www/hoaph-app/php/PHPMailer ] && [ -d "$ARCHIVE/PHPMailer" ]; then
  cp -a "$ARCHIVE/PHPMailer" /var/www/hoaph-app/php/PHPMailer
fi
if [ ! -d /var/www/hoaph-app/php/tcpdf ]; then
  if [ -d /var/www/hoaph/tcpdf ]; then
    cp -a /var/www/hoaph/tcpdf /var/www/hoaph-app/php/tcpdf
  elif [ -d "$ARCHIVE/tcpdf" ]; then
    cp -a "$ARCHIVE/tcpdf" /var/www/hoaph-app/php/tcpdf
  fi
fi
if [ ! -d /var/www/hoaph-app/portal ] && [ -d "$ARCHIVE/portal" ]; then
  mkdir -p /var/www/hoaph-app/portal
  cp -a "$ARCHIVE/portal/index.html" "$ARCHIVE/portal/help.html" "$ARCHIVE/portal/privacy.html" "$ARCHIVE/portal/terms.html" /var/www/hoaph-app/portal/ 2>/dev/null || true
fi
if [ ! -d /var/www/hoaph-app/guardportal ] && [ -d "$ARCHIVE/guardportal" ]; then
  mkdir -p /var/www/hoaph-app/guardportal
  cp -a "$ARCHIVE/guardportal/index.html" /var/www/hoaph-app/guardportal/ 2>/dev/null || true
fi

echo "== retire demo product =="
rm -f /etc/hoaph-saas/tenants/hoaph_demo.php
rm -rf /var/www/hoaph/demo /var/www/hoaph-demo
php -r '
$c = require "/etc/hoaph-saas/config.php";
$pdo = new PDO(
    "mysql:host=" . $c["db_host"] . ";dbname=" . $c["db_name"] . ";charset=utf8mb4",
    $c["db_user"],
    $c["db_pass"],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->prepare("UPDATE saas_tenants SET status = ? WHERE slug = ?")->execute(["cancelled", "demo"]);
echo "demo tenant status updated\n";
'

chown -R www-data:www-data /var/www/hoaph-app
find /var/www/hoaph-app -type d -exec chmod 755 {} \;
find /var/www/hoaph-app -type f -exec chmod 644 {} \;

echo "== apache test + reload =="
apache2ctl configtest
systemctl reload apache2
apache2ctl -S | grep -E "hoaph|wildcard|demo" || true
echo "backup: $BACKUP"
