param(
    [int]$TimeoutSec = 60,
    [string]$LogFile = "tests\_sweep_results.log"
)

$ErrorActionPreference = 'Continue'
if (Test-Path $LogFile) { Remove-Item $LogFile }

# Linux-only tests (require /etc/hoaph-saas/* or /var/www/hoaph-app/* paths)
$skipOnWindows = @(
    'test_account_features.php',
    'test_h1_event_bus_and_h3_audit_chain.php',
    'test_m1_to_m8.php',
    'test_saas_auth.php'
)

$tests = Get-ChildItem tests\test_*.php | Where-Object { $_.Name -ne 'test_bootstrap.php' } | Sort-Object Name
$total = $tests.Count
$idx = 0
$passed = 0
$skipped = 0
$failed = @()
$timedOut = @()

function Parse-Results([string]$out) {
    # Try multiple summary formats; return @{p=passed; t=total} or $null
    $m = [regex]::Match($out, 'Results:\s+(\d+)\s*/\s*(\d+)\s+passed')
    if ($m.Success) { return @{ p = [int]$m.Groups[1].Value; t = [int]$m.Groups[2].Value } }
    $m = [regex]::Match($out, 'RESULTS:\s+(\d+)\s+tests?,\s+(\d+)\s+passed')
    if ($m.Success) { return @{ t = [int]$m.Groups[1].Value; p = [int]$m.Groups[2].Value } }
    $m = [regex]::Match($out, 'RESULTS:\s+(\d+)\s+passed,\s+(\d+)\s+failed')
    if ($m.Success) { $p = [int]$m.Groups[1].Value; $f = [int]$m.Groups[2].Value; return @{ p = $p; t = ($p + $f) } }
    $m = [regex]::Match($out, 'Tests passed:\s+(\d+)[\s\S]*?Tests failed:\s+(\d+)')
    if ($m.Success) { $p = [int]$m.Groups[1].Value; $f = [int]$m.Groups[2].Value; return @{ p = $p; t = ($p + $f) } }
    return $null
}

foreach ($t in $tests) {
    $idx++
    $name = $t.Name
    if ($skipOnWindows -contains $name) {
        $skipped++
        $line = "[{0}/{1}] SKIP {2} (Linux-only)" -f $idx, $total, $name
        Write-Host $line -ForegroundColor Cyan
        Add-Content $LogFile $line
        continue
    }
    $start = Get-Date
    $proc = Start-Process -FilePath 'php' -ArgumentList "-d extension=sodium `"$($t.FullName)`"" -NoNewWindow -PassThru -RedirectStandardOutput "$env:TEMP\test_out.txt" -RedirectStandardError "$env:TEMP\test_err.txt"
    if (-not $proc.WaitForExit($TimeoutSec * 1000)) {
        try { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue } catch {}
        $timedOut += $name
        $line = "[{0}/{1}] TIMEOUT {2}" -f $idx, $total, $name
        Write-Host $line -ForegroundColor Yellow
        Add-Content $LogFile $line
        continue
    }
    $elapsed = ((Get-Date) - $start).TotalSeconds
    $out = (Get-Content "$env:TEMP\test_out.txt" -Raw) + "`n" + (Get-Content "$env:TEMP\test_err.txt" -Raw)
    $r = Parse-Results $out
    if ($r) {
        $p = $r.p; $tot = $r.t
        if ($p -eq $tot) {
            $passed++
            $line = "[{0}/{1}] PASS {2} ({3}/{4}) {5:N1}s" -f $idx, $total, $name, $p, $tot, $elapsed
            Write-Host $line -ForegroundColor Green
        } else {
            $failed += "$name ($p/$tot)"
            $line = "[{0}/{1}] FAIL {2} ({3}/{4}) {5:N1}s" -f $idx, $total, $name, $p, $tot, $elapsed
            Write-Host $line -ForegroundColor Red
            Add-Content $LogFile "==== $name OUTPUT ===="
            Add-Content $LogFile $out
        }
    } else {
        $failed += "$name (NO_RESULTS)"
        $line = "[{0}/{1}] NO_RESULTS {2} {3:N1}s" -f $idx, $total, $name, $elapsed
        Write-Host $line -ForegroundColor Magenta
        Add-Content $LogFile "==== $name OUTPUT ===="
        Add-Content $LogFile $out
    }
    Add-Content $LogFile $line
}

Write-Host ""
Write-Host "===================="
Write-Host "PASSED:    $passed / $total"
Write-Host "SKIPPED:   $skipped"
Write-Host "FAILED:    $($failed.Count)"
Write-Host "TIMED OUT: $($timedOut.Count)"
Write-Host "===================="
if ($failed.Count -gt 0) {
    Write-Host "FAILURES:"
    $failed | ForEach-Object { Write-Host "  $_" }
}
if ($timedOut.Count -gt 0) {
    Write-Host "TIMEOUTS:"
    $timedOut | ForEach-Object { Write-Host "  $_" }
}
