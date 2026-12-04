[CmdletBinding()]
param(
    [ValidateSet('tenant-app', 'saas-platform', 'all')]
    [string[]]$Scope = @('tenant-app'),
    [string]$RemoteHost = 'root@159.198.41.23',
    [string]$KeyPath = (Join-Path $HOME '.ssh/vps_key'),
    [switch]$ReloadApache,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path $PSScriptRoot -Parent
$timestamp = Get-Date -Format 'yyyyMMddHHmmss'
# Pre-change snapshots go OUTSIDE any web-served docroot (never /var/www/...).
# Mirrors the full remote path under here so restores are a plain `cp -a` back.
# /root/deploy-backups already has retention enforced by /opt/hoa_disk_janitor.sh.
$backupRoot = "/root/deploy-backups/$timestamp"

function Assert-LocalPath {
    param(
        [string]$Path,
        [string]$Label
    )

    if (-not (Test-Path -LiteralPath $Path)) {
        throw "$Label not found: $Path"
    }
}

function Escape-RemotePath {
    param([string]$Path)

    return $Path
}

function Get-RemoteParentPath {
    param([string]$Path)

    $normalized = $Path.TrimEnd('/')
    $lastSlash = $normalized.LastIndexOf('/')
    if ($lastSlash -lt 1) {
        return '/'
    }

    return $normalized.Substring(0, $lastSlash)
}

function Get-RemoteBackupPath {
    param([string]$Path)

    # Mirror the absolute remote path (e.g. /var/www/hoaph-app/index.html) under
    # $backupRoot, so a restore is just `cp -a <backup> <original path>`.
    $normalized = $Path.TrimEnd('/')
    return "$backupRoot$normalized"
}

function Invoke-Remote {
    param([string]$Command)

    $normalizedCommand = ($Command -replace "`r", '').Trim()

    if ($DryRun) {
        Write-Host "[dry-run] ssh -i $KeyPath $RemoteHost $normalizedCommand"
        return
    }

    & ssh -i $KeyPath $RemoteHost $normalizedCommand
    if ($LASTEXITCODE -ne 0) {
        throw "Remote command failed with exit code $LASTEXITCODE."
    }
}

function Invoke-ScpCopy {
    param(
        [string]$LocalPath,
        [string]$RemotePath,
        [switch]$Recursive
    )

    if ($DryRun) {
        $prefix = if ($Recursive) { '-r ' } else { '' }
        Write-Host "[dry-run] scp -i $KeyPath ${prefix}$LocalPath ${RemoteHost}:$RemotePath"
        return
    }

    if ($Recursive) {
        & scp -i $KeyPath -r $LocalPath "${RemoteHost}:$RemotePath"
    } else {
        & scp -i $KeyPath $LocalPath "${RemoteHost}:$RemotePath"
    }

    if ($LASTEXITCODE -ne 0) {
        throw "SCP failed with exit code $LASTEXITCODE."
    }
}

function New-Mapping {
    param(
        [string]$LocalRelativePath,
        [string]$RemotePath,
        [ValidateSet('file', 'dir')]
        [string]$Type
    )

    return [ordered]@{
        Local  = Join-Path $repoRoot $LocalRelativePath
        Remote = $RemotePath
        Type   = $Type
    }
}

function Get-TenantAppMappings {
    param([string]$RemoteRoot)

    return @(
        (New-Mapping -LocalRelativePath 'app/index.html' -RemotePath "$RemoteRoot/index.html" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/index.php' -RemotePath "$RemoteRoot/index.php" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/.htaccess' -RemotePath "$RemoteRoot/.htaccess" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/sw.js' -RemotePath "$RemoteRoot/sw.js" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/manifest.json' -RemotePath "$RemoteRoot/manifest.json" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/css' -RemotePath "$RemoteRoot/css" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/js' -RemotePath "$RemoteRoot/js" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/php' -RemotePath "$RemoteRoot/php" -Type 'dir'),
        # Vendor UI libs (Bootstrap, icons, FullCalendar, TinyMCE, Chart.js).
        # Missing this dir breaks tabs/modals/d-none and leaves the email-queue widget stuck visible.
        (New-Mapping -LocalRelativePath 'app/resources' -RemotePath "$RemoteRoot/resources" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/portal' -RemotePath "$RemoteRoot/portal" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/guardportal' -RemotePath "$RemoteRoot/guardportal" -Type 'dir')
    )
}

function Deploy-File {
    param([hashtable]$Mapping)

    Assert-LocalPath -Path $Mapping.Local -Label 'Local file'

    $remotePath = $Mapping.Remote
    $remoteParent = Get-RemoteParentPath -Path $remotePath
    $escapedRemotePath = Escape-RemotePath -Path $remotePath
    $escapedRemoteParent = Escape-RemotePath -Path $remoteParent
    $backupPath = Get-RemoteBackupPath -Path $remotePath
    $escapedBackupPath = Escape-RemotePath -Path $backupPath
    $escapedBackupParent = Escape-RemotePath -Path (Get-RemoteParentPath -Path $backupPath)

    Invoke-Remote -Command "mkdir -p '$escapedRemoteParent'"
    Invoke-Remote -Command "if [ -e '$escapedRemotePath' ]; then mkdir -p '$escapedBackupParent'; cp -a '$escapedRemotePath' '$escapedBackupPath'; fi"
    Invoke-ScpCopy -LocalPath $Mapping.Local -RemotePath $remotePath
}

function Deploy-Directory {
    param([hashtable]$Mapping)

    Assert-LocalPath -Path $Mapping.Local -Label 'Local directory'

    $remotePath = $Mapping.Remote.TrimEnd('/')
    $remoteParent = Get-RemoteParentPath -Path $remotePath
    $escapedRemotePath = Escape-RemotePath -Path $remotePath
    $escapedRemoteParent = Escape-RemotePath -Path $remoteParent
    $backupPath = Get-RemoteBackupPath -Path $remotePath
    $escapedBackupPath = Escape-RemotePath -Path $backupPath
    $escapedBackupParent = Escape-RemotePath -Path (Get-RemoteParentPath -Path $backupPath)

    # Pack locally into a single archive first. Many small files over `scp -r`
    # has proven unreliable/slow on this connection — a run that got interrupted
    # mid-transfer once left a docroot half-deleted, half-copied (real incident,
    # ~6 min of downtime — see NEXT_SESSION_HOAPH.md). A single-stream tar
    # transfer is faster, and extraction happens in a staging dir with an atomic
    # `mv` swap at the end, so an interruption anywhere before the final `mv`
    # leaves the live directory completely untouched instead of half-written.
    $localParent = Split-Path $Mapping.Local -Parent
    $localName = Split-Path $Mapping.Local -Leaf
    $tempTar = Join-Path $env:TEMP "deploy_$([guid]::NewGuid().ToString('N')).tar.gz"
    $remoteTar = "/tmp/$(Split-Path $tempTar -Leaf)"
    $stagingPath = "$escapedRemotePath.__deploy_staging"

    if (-not $DryRun) {
        & tar -czf $tempTar -C $localParent $localName
        if ($LASTEXITCODE -ne 0) { throw "Local tar of '$($Mapping.Local)' failed with exit code $LASTEXITCODE." }
    }

    try {
        Invoke-Remote -Command "mkdir -p '$escapedRemoteParent'"
        Invoke-Remote -Command "if [ -d '$escapedRemotePath' ]; then mkdir -p '$escapedBackupParent'; cp -a '$escapedRemotePath' '$escapedBackupPath'; fi"
        Invoke-ScpCopy -LocalPath $tempTar -RemotePath $remoteTar
        Invoke-Remote -Command "rm -rf '$stagingPath' && mkdir -p '$stagingPath' && tar -xzf '$remoteTar' -C '$stagingPath' --strip-components=1 && rm -f '$remoteTar' && rm -rf '$escapedRemotePath' && mv '$stagingPath' '$escapedRemotePath'"
    } finally {
        if (-not $DryRun -and (Test-Path -LiteralPath $tempTar)) {
            Remove-Item -LiteralPath $tempTar -Force -ErrorAction SilentlyContinue
        }
    }

    if (-not $DryRun) {
        $localCount = (Get-ChildItem -LiteralPath $Mapping.Local -Recurse -File | Measure-Object).Count
        $remoteCountRaw = & ssh -i $KeyPath $RemoteHost "find '$escapedRemotePath' -type f | wc -l"
        $remoteCount = [int]($remoteCountRaw | Select-Object -Last 1)
        # >= not == : some dirs (php/) gain extra vendor files (PHPMailer/tcpdf)
        # in a later step, so remote can legitimately end up with more than local.
        if ($remoteCount -lt $localCount) {
            throw "Post-deploy verification FAILED for $escapedRemotePath : local has $localCount files, remote only has $remoteCount. Remote directory may be incomplete - check before proceeding (backup is at $backupPath)."
        }
        Write-Host "  [verify] $escapedRemotePath : $remoteCount files (local: $localCount) OK"
    }
}

Assert-LocalPath -Path $KeyPath -Label 'SSH key'

$targetMappings = [ordered]@{
    'tenant-app' = Get-TenantAppMappings -RemoteRoot '/var/www/hoaph-app'
    'saas-platform' = @(
        (New-Mapping -LocalRelativePath 'index.html' -RemotePath '/var/www/hoaph/index.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'pricing.html' -RemotePath '/var/www/hoaph/pricing.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'roadmap.html' -RemotePath '/var/www/hoaph/roadmap.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'contact.html' -RemotePath '/var/www/hoaph/contact.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'status.html' -RemotePath '/var/www/hoaph/status.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'about.html' -RemotePath '/var/www/hoaph/about.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'boards.html' -RemotePath '/var/www/hoaph/boards.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'careers.html' -RemotePath '/var/www/hoaph/careers.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'cookies.html' -RemotePath '/var/www/hoaph/cookies.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'developers.html' -RemotePath '/var/www/hoaph/developers.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'homeowners.html' -RemotePath '/var/www/hoaph/homeowners.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'mission.html' -RemotePath '/var/www/hoaph/mission.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'privacy.html' -RemotePath '/var/www/hoaph/privacy.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'terms.html' -RemotePath '/var/www/hoaph/terms.html' -Type 'file'),
        # Stylesheets the marketing pages <link> to. These were previously
        # absent from this list, so every page above shipped referencing a
        # footer stylesheet that was never copied up.
        (New-Mapping -LocalRelativePath 'marketing-footer.css' -RemotePath '/var/www/hoaph/marketing-footer.css' -Type 'file'),
        (New-Mapping -LocalRelativePath 'marketing-carousel.css' -RemotePath '/var/www/hoaph/marketing-carousel.css' -Type 'file'),
        (New-Mapping -LocalRelativePath 'marketing-theme.css' -RemotePath '/var/www/hoaph/marketing-theme.css' -Type 'file'),
        (New-Mapping -LocalRelativePath '.htaccess' -RemotePath '/var/www/hoaph/.htaccess' -Type 'file'),
        (New-Mapping -LocalRelativePath 'js' -RemotePath '/var/www/hoaph/js' -Type 'dir'),
        (New-Mapping -LocalRelativePath 'php' -RemotePath '/var/www/hoaph/php' -Type 'dir'),
        (New-Mapping -LocalRelativePath 'admin' -RemotePath '/var/www/hoaph/admin' -Type 'dir')
    )
}

$selectedScopes = if ($Scope -contains 'all') {
    @('saas-platform', 'tenant-app')
} else {
    $Scope
}

foreach ($selectedScope in $selectedScopes) {
    Write-Host "Deploying scope: $selectedScope"

    # ── Enable maintenance mode before touching any files ──────────────────
    $maintenancePaths = @{
        'tenant-app'         = '/var/www/hoaph-app/maintenance.flag'
        'saas-platform'      = '/var/www/hoaph/maintenance.flag'
    }
    $maintenanceFlagPath = $maintenancePaths[$selectedScope]
    if ($maintenanceFlagPath) {
        $maintenanceParent = Get-RemoteParentPath -Path $maintenanceFlagPath
        Write-Host "  [maintenance] Enabling maintenance mode..."
        Invoke-Remote -Command "mkdir -p '$maintenanceParent' && touch '$maintenanceFlagPath'"
    }

    try {
        foreach ($mapping in $targetMappings[$selectedScope]) {
            Write-Host "  -> $($mapping.Local) => $($mapping.Remote)"
            if ($mapping.Type -eq 'dir') {
                Deploy-Directory -Mapping $mapping
            } else {
                Deploy-File -Mapping $mapping
            }
        }
        if ($selectedScope -eq 'tenant-app') {
            Write-Host "  [libs] Restoring PHPMailer/TCPDF if missing..."
            Invoke-Remote -Command @'
ARCHIVE=/var/www/hoaph/_legacy_archives/hoaph-demo_after_shared_cutover_20260419223241
if [ ! -f /var/www/hoaph-app/php/PHPMailer/PHPMailer.php ]; then
  if [ -d "$ARCHIVE/PHPMailer" ]; then
    cp -a "$ARCHIVE/PHPMailer" /var/www/hoaph-app/php/PHPMailer
  else
    latest=$(ls -d /root/deploy-backups/*/var/www/hoaph-app/php/PHPMailer 2>/dev/null | tail -n 1)
    if [ -n "$latest" ]; then cp -a "$latest" /var/www/hoaph-app/php/PHPMailer; fi
  fi
fi
if [ ! -f /var/www/hoaph-app/php/tcpdf/tcpdf.php ]; then
  if [ -d /var/www/hoaph/tcpdf ]; then cp -a /var/www/hoaph/tcpdf /var/www/hoaph-app/php/tcpdf; else cp -a "$ARCHIVE/tcpdf" /var/www/hoaph-app/php/tcpdf; fi
fi
chown -R www-data:www-data /var/www/hoaph-app/php/PHPMailer /var/www/hoaph-app/php/tcpdf 2>/dev/null || true
'@
        }
    } finally {
        # ── Always lift maintenance mode, even if deployment fails ─────────
        if ($maintenanceFlagPath) {
            Write-Host "  [maintenance] Lifting maintenance mode..."
            Invoke-Remote -Command "rm -f '$maintenanceFlagPath'"
        }
    }
}

if ($ReloadApache) {
    Invoke-Remote -Command 'apache2ctl configtest && systemctl reload apache2'
}

Write-Host 'Deployment complete.'
