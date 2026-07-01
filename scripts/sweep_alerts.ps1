# Mechanical sweep: alert()/confirm() -> App.notify in app.js
# Rules:
#  alert(X) where X contains "Error:" or "failed" or "ERROR"   -> App.notify.error(X)
#  alert(X) where X contains "Please" or "must" or "required"
#                   or "select" or "Maximum" or "library not"
#                   or "Invalid" or "Pick"                     -> App.notify.warning(X)
#  alert(result.message) (no fallback)                          -> App.notify.success(X)
#  alert(X || 'something failed')                               -> App.notify.error(X)
#  alert(X) other                                               -> App.notify.info(X)
#  if (!confirm(X)) ...   -> if (!await App.notify.confirm(X)) ...
#  if (confirm(X)) ...    -> if (await App.notify.confirm(X)) ...
#  return alert(X);       -> { App.notify.warning(X); return; }
#
# Each replacement is a regex pass. Order matters: do `return alert` first,
# then `if (!confirm`, then `if (confirm`, then bare alert.

$path = 'app/js/app.js'
$content = Get-Content -Raw -Path $path

$origCount = ([regex]::Matches($content, '\b(alert|confirm)\s*\(')).Count
Write-Host "Initial alert/confirm count: $origCount"

# 1. `return alert(X);`  -> `{ App.notify.warning(X); return; }`
#    classify by message
$content = [regex]::Replace($content, 'return\s+alert\((?<msg>[^;]+?)\);', {
    param($m)
    $msg = $m.Groups['msg'].Value
    $kind = 'warning'  # validation-style early returns
    if ($msg -match 'failed|Failed|FAILED|Error:|ERROR') { $kind = 'error' }
    return "{ App.notify.$kind($msg); return; }"
})

# 2. `if (!confirm(X))` -> `if (!await App.notify.confirm(X))`
$content = [regex]::Replace($content, 'if\s*\(\s*!\s*confirm\s*\(', 'if (!await App.notify.confirm(')

# 3. `if (confirm(X))` -> `if (await App.notify.confirm(X))`
#    Only at the start of an `if (` (not nested in larger expressions)
$content = [regex]::Replace($content, 'if\s*\(\s*confirm\s*\(', 'if (await App.notify.confirm(')

# 4. `&& confirm(` -> `&& await App.notify.confirm(`  (covers `if (reason && confirm(...))`)
$content = [regex]::Replace($content, '&&\s*confirm\s*\(', '&& await App.notify.confirm(')

# 5. Bare alert(X) classification — done by walking each match.
#    We must avoid matching the literal substring inside string contents (rare here).
$alertRe = [regex]'\balert\s*\(([^;]+?)\)\s*;'
$content = $alertRe.Replace($content, {
    param($m)
    $msg = $m.Groups[1].Value.Trim()

    # Determine kind
    $kind = 'info'

    # Patterns that look like *post-API success* — `alert(result.message)` with no fallback
    if ($msg -match '^result\.message$' -or $msg -match '^result\?\.message$') {
        $kind = 'success'
    }
    elseif ($msg -match 'failed|Failed|FAILED|Error:|ERROR|''Error: ''|cannot|''Failed') {
        $kind = 'error'
    }
    elseif ($msg -match '\bPlease\b|\bmust\b|\brequired\b|\bMaximum\b|library not|\bInvalid\b|\bPick\b|\bSelect\b|''Select |No (data|payment|properties|recipients|delinquent|bookings)|do not match|past date') {
        $kind = 'warning'
    }
    elseif ($msg -match '\|\|\s*''[^'']*(?:failed|Failed|not (?:found|generated)|could not)') {
        # alert(foo || 'something failed') -> error
        $kind = 'error'
    }
    elseif ($msg -match 'success|Success|saved|reconciled|completed|processed') {
        $kind = 'success'
    }

    return "App.notify.$kind($msg);"
})

Set-Content -Path $path -Value $content -NoNewline

$finalCount = ([regex]::Matches($content, '\b(alert|confirm)\s*\(')).Count
Write-Host "Remaining alert/confirm count: $finalCount"
