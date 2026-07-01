[CmdletBinding()]
param(
    [string]$RemoteHost = 'root@159.198.41.23',
    [string]$KeyPath = (Join-Path $HOME '.ssh/vps_key'),
    [string]$SampleTenantHost = 'nuvista-la-bubu.hoaph.site'
)

$ErrorActionPreference = 'Stop'

function Assert-LocalPath {
    param(
        [string]$Path,
        [string]$Label
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        throw "$Label not found: $Path"
    }
}

function Invoke-Remote {
    param([string]$Command)

    $normalizedCommand = ($Command -replace "`r", '').Trim()
    & ssh -i $KeyPath $RemoteHost $normalizedCommand
    if ($LASTEXITCODE -ne 0) {
        throw "Remote command failed with exit code $LASTEXITCODE."
    }
}

Assert-LocalPath -Path $KeyPath -Label 'SSH key'

$remoteCommand = @"
set -eu
echo '== APACHE VHOSTS =='
apache2ctl -S
echo '== ENABLED SITES =='
ls -la /etc/apache2/sites-enabled
echo '== HOAPH =='
sed -n '1,220p' /etc/apache2/sites-enabled/hoaph.conf 2>/dev/null
echo '== HOAPH DEMO =='
sed -n '1,220p' /etc/apache2/sites-enabled/hoaph-demo.conf 2>/dev/null
echo '== HOAPH DEMO HTTPS =='
sed -n '1,220p' /etc/apache2/sites-enabled/hoaph-demo-le-ssl.conf 2>/dev/null
echo '== WILDCARD HTTP =='
sed -n '1,220p' /etc/apache2/sites-enabled/hoaph-wildcard.conf 2>/dev/null
echo '== WILDCARD HTTPS =='
sed -n '1,260p' /etc/apache2/sites-enabled/hoaph-wildcard-ssl.conf 2>/dev/null
echo '== DEPLOYED ROOTS =='
find /var/www -maxdepth 2 -mindepth 1 -type d \( -name hoaph -o -name hoaph-app -o -name html -o -name tenants -o -name hoaph-data \) | sort
echo '== LEGACY TENANT DIRS =='
find /var/www/hoaph/tenants -maxdepth 2 -mindepth 1 -type d 2>/dev/null | sort || true
echo '== ACTIVE REFERENCES TO LEGACY TENANT DIRS =='
grep -RIn '/var/www/hoaph/tenants' /etc/apache2 /etc/cron* /etc/systemd /root /usr/local/bin /var/www 2>/dev/null | head -n 100 || true
echo '== SAMPLE LOCAL REQUEST =='
curl -sk --resolve ${SampleTenantHost}:443:127.0.0.1 https://${SampleTenantHost}/ | sed -n '1,120p'
"@

Write-Host "Auditing VPS topology on $RemoteHost"
Invoke-Remote -Command $remoteCommand
