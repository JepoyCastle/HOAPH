<#
.SYNOPSIS
    Post-tool-use hook: checks PHP files for hardcoded credentials,
    missing strict_types, SQL injection patterns, and other pitfalls.
.DESCRIPTION
    Receives JSON on stdin from the hook system. Extracts the affected
    file path, runs checks, and returns a systemMessage with warnings.
    Exit 0 = success (with optional warnings), Exit 2 = blocking error.
#>

# Read hook input from stdin
$inputJson = $null
try {
    $inputJson = [Console]::In.ReadToEnd() | ConvertFrom-Json
} catch {
    # No stdin or invalid JSON — nothing to check
    exit 0
}

# Extract the file path from the tool output
$toolName = $inputJson.toolName
$filePath = $null

# Only check file-editing tools
$editTools = @('create_file', 'replace_string_in_file', 'multi_replace_string_in_file', 'edit_notebook_file')
if ($toolName -notin $editTools) {
    exit 0
}

# Try to extract file path from tool input
try {
    $filePath = $inputJson.toolInput.filePath
    if (-not $filePath) {
        $filePath = $inputJson.toolInput.replacements[0].filePath
    }
} catch {
    exit 0
}

if (-not $filePath -or -not (Test-Path $filePath)) {
    exit 0
}

# Only check PHP and JS files
$isPHP = $filePath -match '\.php$'
$isJS = $filePath -match '\.js$'
if (-not $isPHP -and -not $isJS) {
    exit 0
}

$warnings = @()
$blocks = @()

try {
    $content = Get-Content $filePath -Raw -ErrorAction Stop
    $lines = Get-Content $filePath -ErrorAction Stop
} catch {
    exit 0
}

$lineCount = $lines.Count

# ============================================================
# JS FILE CHECKS
# ============================================================
if ($isJS) {
    for ($i = 0; $i -lt $lineCount; $i++) {
        $line = $lines[$i]
        if ($line -match '^\s*(//|\*|/\*)') { continue }

        # CHECK JS-1: Raw fetch() instead of App.api()
        if ($line -match '\bfetch\s*\(' -and $line -notmatch 'App\.api') {
            $warnings += "Line $($i+1): Raw fetch() detected — use App.api(action, payload, method) instead"
        }

        # CHECK JS-2: innerHTML without sanitizeHTML()
        if ($line -match '\.innerHTML\s*=' -and $line -notmatch 'sanitizeHTML') {
            $warnings += "Line $($i+1): .innerHTML assignment without sanitizeHTML() — XSS risk"
        }
    }

    # Build JS response and exit
    if ($warnings.Count -gt 0) {
        $fileName = Split-Path $filePath -Leaf
        $messages = @("Warnings:")
        $messages += $warnings | ForEach-Object { "  - $_" }
        $response = @{
            systemMessage = "[code-quality-check] $fileName`n" + ($messages -join "`n")
        } | ConvertTo-Json -Compress
        Write-Output $response
    }
    exit 0
}

# ============================================================
# PHP FILE CHECKS (below this point)
# ============================================================

# ============================================================
# CHECK 1: Hardcoded credentials
# ============================================================
$credentialPatterns = @(
    @{ Pattern = '(?i)(password|passwd|pwd)\s*=\s*[''"][^''"]{3,}[''"]'; Label = 'Hardcoded password' },
    @{ Pattern = '(?i)(api[_-]?key|apikey)\s*=\s*[''"][^''"]{8,}[''"]'; Label = 'Hardcoded API key' },
    @{ Pattern = '(?i)(secret|token)\s*=\s*[''"][A-Za-z0-9+/=]{16,}[''"]'; Label = 'Hardcoded secret/token' },
    @{ Pattern = '(?i)(aws|azure|gcp|firebase)[_-]?(key|secret|token|credential)\s*=\s*[''"]'; Label = 'Cloud credential' }
)

# Exclude known safe patterns (config.php returns credentials by design, test files use demo data)
$isConfig = $filePath -match '(config\.php|\.env|\.ini)$'
$isTest = $filePath -match '(test_|tests[/\\]).*\.php$'

if (-not $isConfig -and -not $isTest) {
    for ($i = 0; $i -lt $lineCount; $i++) {
        $line = $lines[$i]
        # Skip comments
        if ($line -match '^\s*(//|#|\*|/\*)') { continue }
        # Skip password_hash / password_verify calls (these are correct usage)
        if ($line -match 'password_(hash|verify|needs_rehash)') { continue }
        # Skip variable assignments that reference other variables
        if ($line -match '(password|passwd|pwd)\s*=\s*\$') { continue }

        foreach ($cp in $credentialPatterns) {
            if ($line -match $cp.Pattern) {
                $blocks += "Line $($i+1): $($cp.Label) detected — move to config.php or environment variable"
            }
        }
    }
}

# ============================================================
# CHECK 2: Missing declare(strict_types=1)
# ============================================================
$isNewFile = $toolName -eq 'create_file'
$hasStrictTypes = $content -match 'declare\s*\(\s*strict_types\s*=\s*1\s*\)'
$hasPhpTag = $content -match '<\?php'

if ($hasPhpTag -and -not $hasStrictTypes -and $isNewFile) {
    $warnings += "Missing declare(strict_types=1) — required in all new PHP files"
}

# ============================================================
# CHECK 3: SQL injection patterns
# ============================================================
for ($i = 0; $i -lt $lineCount; $i++) {
    $line = $lines[$i]
    # Skip comments
    if ($line -match '^\s*(//|#|\*|/\*)') { continue }

    # Direct variable interpolation in SQL strings
    if ($line -match '(query|exec|prepare)\s*\(\s*"[^"]*\$[a-zA-Z_]') {
        $blocks += "Line $($i+1): Possible SQL injection — variable interpolated in query string. Use prepared statements with ? placeholders"
    }
    # Concatenation in query
    if ($line -match '(query|exec)\s*\(.*\.\s*\$_(GET|POST|REQUEST|COOKIE)') {
        $blocks += "Line $($i+1): SQL injection — superglobal concatenated into query. Use PDO prepared statements"
    }
    # sprintf in query
    if ($line -match '(query|exec|prepare)\s*\(\s*sprintf') {
        $warnings += "Line $($i+1): sprintf in SQL query — prefer prepared statements with ? placeholders"
    }
}

# ============================================================
# CHECK 4: display_errors enabled
# ============================================================
if ($content -match "display_errors[''\"]\s*,\s*[''\"](1|on|true)[''\"]\s*\)" -and $filePath -notmatch 'test') {
    $warnings += "display_errors is enabled — must be 0 in production code"
}

# ============================================================
# CHECK 5: Dangerous functions (LEVEL 2 — WARNING only)
# ============================================================
$dangerousFns = @('eval\s*\(', 'exec\s*\((?!ute)', 'system\s*\(', 'passthru\s*\(', 'shell_exec\s*\(', 'proc_open\s*\(')
for ($i = 0; $i -lt $lineCount; $i++) {
    $line = $lines[$i]
    if ($line -match '^\s*(//|#|\*|/\*)') { continue }
    foreach ($fn in $dangerousFns) {
        if ($line -match $fn) {
            $fnName = ($fn -replace '\s*\\.*', '')
            $warnings += "Line $($i+1): Dangerous function $fnName() — review for command injection risk"
        }
    }
}

# ============================================================
# CHECK 7: Missing CSRF on state-changing endpoints (LEVEL 1 — BLOCK)
# ============================================================
# If the file handles POST/PUT/DELETE and doesn't verify CSRF, flag it
$isApiEntry = $filePath -match '(api|portal_api|guard_api)\.php$'
if ($isApiEntry) {
    $hasCsrfCheck = $content -match 'hash_equals.*csrf|X-CSRF-TOKEN|csrf_token'
    $hasStateChanges = $content -match '(INSERT|UPDATE|DELETE)\s+'
    if ($hasStateChanges -and -not $hasCsrfCheck) {
        $blocks += "API entry point handles state-changing requests but has no CSRF token verification"
    }
}

# ============================================================
# CHECK 6: Error suppression operator
# ============================================================
for ($i = 0; $i -lt $lineCount; $i++) {
    $line = $lines[$i]
    if ($line -match '^\s*(//|#|\*|/\*)') { continue }
    if ($line -match '@\$' -or $line -match '@[a-zA-Z_]+\s*\(') {
        # Allow @session_start, @mkdir which are common safe uses
        if ($line -notmatch '@(session_start|mkdir|unlink|rmdir|fclose)') {
            $warnings += "Line $($i+1): Error suppression operator (@) hides failures — use try/catch instead"
        }
    }
}

# ============================================================
# BUILD RESPONSE
# ============================================================
$messages = @()

if ($blocks.Count -gt 0) {
    $messages += "BLOCKED — fix before proceeding:"
    $messages += $blocks | ForEach-Object { "  - $_" }
}
if ($warnings.Count -gt 0) {
    $messages += "Warnings:"
    $messages += $warnings | ForEach-Object { "  - $_" }
}

if ($blocks.Count -gt 0) {
    # Return blocking response
    $response = @{
        decision = "block"
        reason = ($messages -join "`n")
    } | ConvertTo-Json -Compress
    Write-Output $response
    exit 2
}

if ($warnings.Count -gt 0) {
    # Return non-blocking warnings as system message
    $fileName = Split-Path $filePath -Leaf
    $response = @{
        systemMessage = "[code-quality-check] $fileName`n" + ($messages -join "`n")
    } | ConvertTo-Json -Compress
    Write-Output $response
    exit 0
}

# All clear
exit 0
