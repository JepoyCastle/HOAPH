[CmdletBinding()]
param(
    [ValidateSet('tenant-app', 'saas-platform', 'all')]
    [string[]]$Scope = @('tenant-app'),
    [string]$RemoteHost = 'root@159.198.41.23',
    [string]$KeyPath = (Join-Path $HOME '.ssh/vps_key'),
    [switch]$ReloadApache,
    [switch]$DryRun,
    # Per-item deploy (HOAPH-OPS): -Files ships ONLY the listed repo-relative
    # files, atomically, after a labelled backup. See Deploy-FileSet below.
    [string[]]$Files,
    [string]$Label,
    [switch]$AllowDirty
)

$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path $PSScriptRoot -Parent
$timestamp = Get-Date -Format 'yyyyMMddHHmmss'
# Pre-change snapshots go OUTSIDE any web-served docroot (never /var/www/...).
# Mirrors the full remote path under here so restores are a plain `cp -a` back.
# /root/deploy-backups already has retention enforced by /opt/hoa_disk_janitor.sh.
if ($Label -and $Label -notmatch '^[A-Za-z0-9][A-Za-z0-9._-]{0,40}$') {
    throw "Invalid -Label '$Label' (letters, digits, dot, dash, underscore; max 41 characters)."
}
# Labelled deploys land in /root/deploy-backups/<Label>-<timestamp>.
$backupRoot = if ($Label) { "/root/deploy-backups/$Label-$timestamp" } else { "/root/deploy-backups/$timestamp" }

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

# ─────────────────────────────────────────────────────────────────────────────
# Per-item deploy (HOAPH-OPS)
#
#   .\scripts\deploy_vps.ps1 -Label HOAPH-25 -Files .htaccess,pricing.html
#
# Ships ONLY the listed files. Unlike -Scope (which replaces whole directories
# from the working tree), this:
#   - refuses files with uncommitted changes (unless -AllowDirty) and uploads the
#     COMMITTED blob, so unrelated local edits can never leak to production;
#   - lints PHP locally, then again on the server before touching anything live;
#   - backs up every file it replaces to /root/deploy-backups/<Label>-<timestamp>
#     and writes MANIFEST + ROLLBACK.sh there;
#   - swaps each file with an atomic rename (<file>.__new -> <file>), keeping the
#     owner and mode of the file it replaces;
#   - smoke-tests the main site, the API and a QA tenant, and rolls itself back
#     if any check fails.
# No maintenance flag is needed: nothing is deleted and each swap is one rename.
# ─────────────────────────────────────────────────────────────────────────────
function Resolve-FileTarget {
    # Repo-relative path -> live path. Everything else is refused on purpose:
    # deploy/, migrations/, scripts/, tests/ and docs/ never go to a docroot.
    param([string]$RelPath)

    if ($RelPath -notmatch '^[A-Za-z0-9._/-]+$' -or $RelPath -match '\.\.' -or $RelPath.StartsWith('/')) {
        throw "Refusing path '$RelPath' (letters, digits and . _ - / only; no '..')."
    }
    if ($RelPath -match '^app/(.+)$') { return "/var/www/hoaph-app/$($Matches[1])" }
    if ($RelPath -match '^(admin|php|js|img)/.+$') { return "/var/www/hoaph/$RelPath" }
    if ($RelPath -match '^[A-Za-z0-9_-]+\.(html|css)$' -or $RelPath -eq '.htaccess' -or $RelPath -in @('robots.txt', 'sitemap.xml', 'favicon.ico')) {
        return "/var/www/hoaph/$RelPath"
    }
    throw "Refusing '$RelPath': not a deployable path. Allowed: app/*, admin/*, php/*, js/*, img/*, root *.html / *.css / .htaccess / robots.txt / sitemap.xml / favicon.ico."
}

function Assert-FileCommitted {
    param([string]$RelPath)

    $ErrorActionPreference = 'Continue'
    $status = & git -C $repoRoot status --porcelain -- $RelPath
    if ($LASTEXITCODE -ne 0) { throw "git status failed for $RelPath." }
    if ($status -and -not $AllowDirty) {
        throw "'$RelPath' has uncommitted changes ($status). Commit it first (one commit per item) or pass -AllowDirty."
    }
}

function Save-GitBlob {
    # Writes the committed content of a file (HEAD:<path>) to disk, byte for byte.
    param([string]$Rev, [string]$Dest)

    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = 'git'
    $psi.Arguments = "-C `"$repoRoot`" cat-file blob $Rev"
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.UseShellExecute = $false
    $proc = [System.Diagnostics.Process]::Start($psi)
    $out = [System.IO.File]::Create($Dest)
    try { $proc.StandardOutput.BaseStream.CopyTo($out) } finally { $out.Close() }
    $proc.WaitForExit()
    if ($proc.ExitCode -ne 0) { throw "git cat-file $Rev failed: $($proc.StandardError.ReadToEnd())" }
}

$script:RemoteDeployTemplate = @'
#!/bin/bash
# Generated by scripts/deploy_vps.ps1 (Deploy-FileSet). Label=__LABEL__ commit=__HEAD__
set -u
BK='__BK__'
TARGETS=( __TARGETS__ )
mkdir -p "$BK"
echo "# label __LABEL__  commit __HEAD__  stamp __TS__" > "$BK/MANIFEST"

# 1) Lint everything that was uploaded BEFORE touching a live file.
fail=0
for t in "${TARGETS[@]}"; do
  n="$t.__new"
  if [ ! -f "$n" ]; then echo "MISSING upload: $n"; fail=1; continue; fi
  case "$t" in
    *.php) php -l "$n" > /dev/null || { echo "PHP LINT FAILED: $t"; fail=1; } ;;
  esac
done
if [ "$fail" -ne 0 ]; then
  for t in "${TARGETS[@]}"; do rm -f "$t.__new"; done
  echo "ABORTED before touching any live file."
  exit 1
fi

# 2) Back up, keep owner/mode, swap with an atomic rename.
for t in "${TARGETS[@]}"; do
  n="$t.__new"
  if [ -e "$t" ]; then
    mkdir -p "$BK$(dirname "$t")"
    cp -a "$t" "$BK$t"
    chown --reference="$t" "$n"
    chmod --reference="$t" "$n"
    echo "M $t" >> "$BK/MANIFEST"
  else
    chown www-data:www-data "$n"
    chmod 644 "$n"
    echo "A $t" >> "$BK/MANIFEST"
  fi
  mv -f "$n" "$t"
  sha256sum "$t" | sed 's/^/# sha256 /' >> "$BK/MANIFEST"
done

cat > "$BK/ROLLBACK.sh" <<'RB'
#!/bin/bash
# Restores every file this deploy replaced; removes the ones it added.
set -u
BK="$(cd "$(dirname "$0")" && pwd)"
while read -r kind path; do
  case "$kind" in
    M) cp -a "$BK$path" "$path" && echo "restored $path" ;;
    A) rm -f "$path" && echo "removed $path" ;;
  esac
done < "$BK/MANIFEST"
RB
chmod 700 "$BK/ROLLBACK.sh"

# 3) Smoke checks (from the VPS, straight at the local Apache). Roll back on any failure.
smoke_fail=0
chk() {
  code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 25 --resolve "$1:443:127.0.0.1" "$2" 2>/dev/null || true)
  [ -n "$code" ] || code=000
  if echo "$code" | grep -Eq "^($3)$"; then echo "  smoke OK    $2 -> $code"; else echo "  smoke FAIL  $2 -> $code (expected $3)"; smoke_fail=1; fi
}
chk hoaph.site https://hoaph.site/ '200'
chk hoaph.site https://hoaph.site/php/api.php '200|400|401|403'
chk qatest-lakeside-hoa.hoaph.site https://qatest-lakeside-hoa.hoaph.site/ '200'
if [ -f /var/www/hoaph-app/php/PHPMailer/PHPMailer.php ]; then echo "  smoke OK    PHPMailer present"; else echo "  smoke FAIL  PHPMailer missing"; smoke_fail=1; fi
if [ "$smoke_fail" -ne 0 ]; then
  echo "SMOKE FAILED - rolling back from $BK"
  bash "$BK/ROLLBACK.sh"
  exit 2
fi
echo "DEPLOYED  backup=$BK"
'@

function Deploy-FileSet {
    if (-not $Label) { throw '-Files requires -Label (for example -Label HOAPH-25).' }

    $ErrorActionPreference = 'Continue'   # native stderr must not abort; exit codes are checked explicitly
    # `powershell -File x.ps1 -Files a,b` delivers ONE string "a,b" (arrays are only split in-session).
    $fileList = @($Files | ForEach-Object { $_ -split '[,;]' } | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    $headSha = ((& git -C $repoRoot rev-parse --short HEAD) | Select-Object -First 1).Trim()
    $stage = Join-Path $env:TEMP "hoaph_deploy_$timestamp"
    New-Item -ItemType Directory -Force -Path $stage | Out-Null

    try {
        $items = @()
        $n = 0
        foreach ($f in $fileList) {
            $rel = ($f -replace '\\', '/') -replace '^\./', ''
            $remote = Resolve-FileTarget -RelPath $rel    # validate the path BEFORE touching the filesystem
            $workCopy = Join-Path $repoRoot $rel
            Assert-LocalPath -Path $workCopy -Label 'Local file'
            Assert-FileCommitted -RelPath $rel

            if ($AllowDirty) {
                $source = $workCopy
            } else {
                $n++
                $source = Join-Path $stage ('f{0:D3}' -f $n)
                Save-GitBlob -Rev "HEAD:$rel" -Dest $source
            }
            if ($rel -like '*.php') {
                & php -l $source | Out-Null
                if ($LASTEXITCODE -ne 0) { throw "php -l failed for $rel" }
            }
            if ($rel -like '*.js') {
                & node --check $source | Out-Null
                if ($LASTEXITCODE -ne 0) { Write-Warning "node --check reported errors for $rel (ES-module files can false-positive)." }
            }
            $items += [pscustomobject]@{ Rel = $rel; Source = $source; Remote = $remote }
        }

        Write-Host "Per-file deploy: label=$Label commit=$headSha backup=$backupRoot"
        foreach ($it in $items) { Write-Host "  $($it.Rel) => $($it.Remote)" }

        foreach ($it in $items) {
            Invoke-Remote -Command "mkdir -p '$(Get-RemoteParentPath -Path $it.Remote)'"
            Invoke-ScpCopy -LocalPath $it.Source -RemotePath "$($it.Remote).__new"
        }

        $targets = ($items | ForEach-Object { "'" + $_.Remote + "'" }) -join ' '
        $body = $script:RemoteDeployTemplate.Replace('__TARGETS__', $targets).Replace('__BK__', $backupRoot).Replace('__LABEL__', $Label).Replace('__HEAD__', $headSha).Replace('__TS__', $timestamp)
        $localScript = Join-Path $stage 'deploy.sh'
        [System.IO.File]::WriteAllText($localScript, ($body -replace "`r`n", "`n"), (New-Object System.Text.UTF8Encoding($false)))
        $remoteScript = "/tmp/hoaph_deploy_$timestamp.sh"
        Invoke-ScpCopy -LocalPath $localScript -RemotePath $remoteScript
        Invoke-Remote -Command "bash '$remoteScript'; rc=`$?; rm -f '$remoteScript'; exit `$rc"
    } finally {
        if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force -ErrorAction SilentlyContinue }
    }
}

Assert-LocalPath -Path $KeyPath -Label 'SSH key'

# Per-item deploy path (HOAPH-OPS). Leaves the -Scope logic below untouched.
if ($Files) {
    Deploy-FileSet
    Write-Host 'Per-file deployment complete.'
    return
}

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
    # Backup folders are "<timestamp>" or "<Label>-<timestamp>": sort on the timestamp suffix.
    latest=$(for d in /root/deploy-backups/*/var/www/hoaph-app/php/PHPMailer; do [ -d "$d" ] || continue; b=${d#/root/deploy-backups/}; b=${b%%/*}; printf '%s %s\n' "${b##*-}" "$d"; done | sort | tail -n 1 | cut -d' ' -f2-)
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
