[CmdletBinding()]
param(
    [ValidateSet('tenant-app', 'saas-platform', 'labelle-production', 'all')]
    [string[]]$Scope = @('tenant-app'),
    [string]$RemoteHost = 'root@159.198.41.23',
    [string]$KeyPath = (Join-Path $HOME '.ssh/vps_key'),
    [switch]$ReloadApache,
    [switch]$DryRun
)

$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path $PSScriptRoot -Parent
$timestamp = Get-Date -Format 'yyyyMMddHHmmss'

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
        (New-Mapping -LocalRelativePath 'app/sw.js' -RemotePath "$RemoteRoot/sw.js" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/manifest.json' -RemotePath "$RemoteRoot/manifest.json" -Type 'file'),
        (New-Mapping -LocalRelativePath 'app/css' -RemotePath "$RemoteRoot/css" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/js' -RemotePath "$RemoteRoot/js" -Type 'dir'),
        (New-Mapping -LocalRelativePath 'app/php' -RemotePath "$RemoteRoot/php" -Type 'dir')
    )
}

function Deploy-File {
    param([hashtable]$Mapping)

    Assert-LocalPath -Path $Mapping.Local -Label 'Local file'

    $remotePath = $Mapping.Remote
    $remoteParent = Get-RemoteParentPath -Path $remotePath
    $escapedRemotePath = Escape-RemotePath -Path $remotePath
    $escapedRemoteParent = Escape-RemotePath -Path $remoteParent

    Invoke-Remote -Command "mkdir -p '$escapedRemoteParent'"
    Invoke-Remote -Command "if [ -e '$escapedRemotePath' ]; then cp -a '$escapedRemotePath' '$escapedRemotePath.bak.$timestamp'; fi"
    Invoke-ScpCopy -LocalPath $Mapping.Local -RemotePath $remotePath
}

function Deploy-Directory {
    param([hashtable]$Mapping)

    Assert-LocalPath -Path $Mapping.Local -Label 'Local directory'

    $remotePath = $Mapping.Remote.TrimEnd('/')
    $remoteParent = Get-RemoteParentPath -Path $remotePath
    $escapedRemotePath = Escape-RemotePath -Path $remotePath
    $escapedRemoteParent = Escape-RemotePath -Path $remoteParent

    Invoke-Remote -Command "mkdir -p '$escapedRemoteParent'"
    Invoke-Remote -Command "if [ -d '$escapedRemotePath' ]; then cp -a '$escapedRemotePath' '$escapedRemotePath.bak.$timestamp'; rm -rf '$escapedRemotePath'; fi"
    Invoke-ScpCopy -LocalPath $Mapping.Local -RemotePath $remoteParent -Recursive
}

Assert-LocalPath -Path $KeyPath -Label 'SSH key'

$targetMappings = [ordered]@{
    'tenant-app' = Get-TenantAppMappings -RemoteRoot '/var/www/hoaph-app'
    'saas-platform' = @(
        (New-Mapping -LocalRelativePath 'index.html' -RemotePath '/var/www/hoaph/index.html' -Type 'file'),
        (New-Mapping -LocalRelativePath 'js' -RemotePath '/var/www/hoaph/js' -Type 'dir'),
        (New-Mapping -LocalRelativePath 'php' -RemotePath '/var/www/hoaph/php' -Type 'dir'),
        (New-Mapping -LocalRelativePath 'admin' -RemotePath '/var/www/hoaph/admin' -Type 'dir')
    )
    'labelle-production' = Get-TenantAppMappings -RemoteRoot '/var/www/html'
}

$selectedScopes = if ($Scope -contains 'all') {
    @('saas-platform', 'tenant-app', 'labelle-production')
} else {
    $Scope
}

foreach ($selectedScope in $selectedScopes) {
    Write-Host "Deploying scope: $selectedScope"

    # ── Enable maintenance mode before touching any files ──────────────────
    $maintenancePaths = @{
        'tenant-app'         = '/var/www/hoaph-app/maintenance.flag'
        'saas-platform'      = '/var/www/hoaph/maintenance.flag'
        'labelle-production' = '/var/www/html/maintenance.flag'
    }
    $maintenanceFlagPath = $maintenancePaths[$selectedScope]
    if ($maintenanceFlagPath) {
        Write-Host "  [maintenance] Enabling maintenance mode..."
        Invoke-Remote -Command "touch '$maintenanceFlagPath'"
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
