# Walk back from each `await App.notify.confirm` and async-ify the enclosing
# function header (arrow head matched at end-of-line so we don't pick a nested arrow).
$path = 'app/js/app.js'
$lines = Get-Content -Path $path
$total = $lines.Count

$awaitIdx = @()
for ($i = 0; $i -lt $total; $i++) {
    if ($lines[$i] -match 'await\s+App\.notify\.confirm\s*\(') { $awaitIdx += $i }
}

$patched = 0
$noOpenerFound = 0
$openerLines = @{}

foreach ($idx in $awaitIdx) {
    $awaitLine = $lines[$idx]
    $awaitIndent = ($awaitLine -replace '^(\s*).*$', '$1').Length

    $found = $false
    $back = [Math]::Max(0, $idx - 200)
    for ($j = $idx - 1; $j -ge $back; $j--) {
        $L = $lines[$j]
        $indent = ($L -replace '^(\s*).*$', '$1').Length
        if ($indent -gt $awaitIndent) { continue }
        if ($L -match '^\s*$' -or $L -match '^\s*//') { continue }

        $isOpener = $false
        $newL = $L

        if ($L -match '\bfunction\s*[A-Za-z_$0-9]*\s*\([^)]*\)\s*\{\s*$') {
            $isOpener = $true
            if ($L -notmatch '\basync\s+function\b') {
                $newL = $L -replace '\bfunction\b', 'async function'
            }
        }
        elseif ($L -match '(\([^()]*\)|[A-Za-z_$][A-Za-z_$0-9]*)\s*=>\s*[\{\(]\s*$') {
            $isOpener = $true
            if ($L -notmatch 'async\s+(?:\([^()]*\)|[A-Za-z_$][A-Za-z_$0-9]*)\s*=>\s*[\{\(]\s*$') {
                $newL = [regex]::Replace($L, '((?:\([^()]*\)|[A-Za-z_$][A-Za-z_$0-9]*))(\s*=>\s*[\{\(]\s*)$', 'async $1$2')
            }
        }
        elseif ($L -match '^\s*(?!if\b|for\b|while\b|switch\b|catch\b|else\b|do\b|return\b|try\b)([A-Za-z_$][A-Za-z_$0-9]*)\s*\([^)]*\)\s*\{\s*$') {
            $isOpener = $true
            $name = $matches[1]
            if ($L -notmatch '\basync\s+[A-Za-z_$]') {
                $newL = $L -replace "(^\s*)$name\s*\(", "`${1}async $name("
            }
        }

        if ($isOpener) {
            if ($newL -ne $L -and -not $openerLines.ContainsKey($j)) {
                $lines[$j] = $newL
                $openerLines[$j] = $true
                $patched++
            }
            $found = $true
            break
        }
    }
    if (-not $found) {
        $noOpenerFound++
        $snip = $awaitLine.Trim()
        if ($snip.Length -gt 80) { $snip = $snip.Substring(0, 80) }
        Write-Host ("  no opener for line {0}: {1}" -f ($idx + 1), $snip)
    }
}

Write-Host "Patched openers: $patched"
Write-Host "No opener found: $noOpenerFound"
Set-Content -Path $path -Value ($lines -join "`r`n") -NoNewline
