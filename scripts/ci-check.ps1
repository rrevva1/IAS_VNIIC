<#
.SYNOPSIS
    Offline local CI gate for IAS UTS (Windows PowerShell 5.1 compatible).
.DESCRIPTION
    Runs 5 sequential quality & security gates without requiring internet access:
      1. PHP Lint (php -l on controllers, models, components, commands, views, tests, config)
      2. JS Syntax (node --check on web/js and web/layouts/js)
      3. Intranet Offline Check (no external CDN URLs in views, assets, css, js, layouts)
      4. Static Security Check (no hardcoded secrets in tracked config files; .env & .local_keys.php gitignored)
      5. Automated Tests (Codeception unit + functional suites, skipped with -SkipTests)
.PARAMETER SkipTests
    Skip Stage 5 (Codeception tests) for fast pre-commit linting.
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\ci-check.ps1
    powershell -ExecutionPolicy Bypass -File scripts\ci-check.ps1 -SkipTests
#>
[CmdletBinding()]
param(
    [switch]$SkipTests
)

$ErrorActionPreference = 'Stop'

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$AppRoot = Join-Path $RepoRoot 'ias_uch_vnii'

if (-not (Test-Path $AppRoot)) {
    Write-Host "[ERROR] Application directory not found: $AppRoot" -ForegroundColor Red
    exit 1
}

$Results = New-Object System.Collections.Generic.List[object]

function Add-StageResult {
    param(
        [string]$Stage,
        [string]$Status,
        [string]$Details,
        [double]$Seconds
    )
    $Results.Add([PSCustomObject]@{
        Stage   = $Stage
        Status  = $Status
        Details = $Details
        Time    = ('{0:N2}s' -f $Seconds)
    })
}

function Write-StageHeader {
    param([string]$Title)
    Write-Host ""
    Write-Host ("=== " + $Title + " ===") -ForegroundColor Cyan
}

# ---------------------------------------------------------------------------
# Stage 1: PHP Lint
# ---------------------------------------------------------------------------
Write-StageHeader "Stage 1/5: PHP Lint"
$sw = [System.Diagnostics.Stopwatch]::StartNew()
$phpDirs = @('controllers', 'models', 'components', 'commands', 'views', 'tests', 'config')
$phpFiles = New-Object System.Collections.Generic.List[string]

foreach ($relDir in $phpDirs) {
    $fullDir = Join-Path $AppRoot $relDir
    if (Test-Path $fullDir) {
        Get-ChildItem -Path $fullDir -Filter '*.php' -Recurse -File | ForEach-Object {
            $norm = $_.FullName -replace '\\', '/'
            if ($norm -notmatch '/(vendor|runtime)/') {
                $phpFiles.Add($_.FullName)
            }
        }
    }
}

$phpErrors = New-Object System.Collections.Generic.List[string]
foreach ($file in $phpFiles) {
    $lintOut = & php -l $file 2>&1
    if ($LASTEXITCODE -ne 0) {
        $phpErrors.Add(($lintOut | Out-String).Trim())
    }
}
$sw.Stop()

if ($phpErrors.Count -eq 0) {
    Write-Host ("  PASS: {0} PHP files checked" -f $phpFiles.Count) -ForegroundColor Green
    Add-StageResult -Stage "1. PHP Lint" -Status "PASS" -Details ("{0} files" -f $phpFiles.Count) -Seconds $sw.Elapsed.TotalSeconds
} else {
    foreach ($err in $phpErrors) {
        Write-Host ("  FAIL: " + $err) -ForegroundColor Red
    }
    Add-StageResult -Stage "1. PHP Lint" -Status "FAIL" -Details ("{0} error(s) in {1} files" -f $phpErrors.Count, $phpFiles.Count) -Seconds $sw.Elapsed.TotalSeconds
}

# ---------------------------------------------------------------------------
# Stage 2: JS Syntax
# ---------------------------------------------------------------------------
Write-StageHeader "Stage 2/5: JS Syntax"
$sw = [System.Diagnostics.Stopwatch]::StartNew()
$jsDirs = @(
    (Join-Path $AppRoot 'web\js'),
    (Join-Path $AppRoot 'web\layouts\js')
)
$jsFiles = New-Object System.Collections.Generic.List[string]
foreach ($dir in $jsDirs) {
    if (Test-Path $dir) {
        Get-ChildItem -Path $dir -Filter '*.js' -Recurse -File | ForEach-Object {
            $jsFiles.Add($_.FullName)
        }
    }
}

$nodeCmd = Get-Command node -ErrorAction SilentlyContinue
if ($null -eq $nodeCmd) {
    $sw.Stop()
    Write-Host "  FAIL: node.exe not found in PATH" -ForegroundColor Red
    Add-StageResult -Stage "2. JS Syntax" -Status "FAIL" -Details "node not found" -Seconds $sw.Elapsed.TotalSeconds
} else {
    $jsErrors = New-Object System.Collections.Generic.List[string]
    foreach ($file in $jsFiles) {
        $checkOut = & node --check $file 2>&1
        if ($LASTEXITCODE -ne 0) {
            $jsErrors.Add(($file + ': ' + (($checkOut | Out-String).Trim())))
        }
    }
    $sw.Stop()

    if ($jsErrors.Count -eq 0) {
        Write-Host ("  PASS: {0} JS files checked" -f $jsFiles.Count) -ForegroundColor Green
        Add-StageResult -Stage "2. JS Syntax" -Status "PASS" -Details ("{0} files" -f $jsFiles.Count) -Seconds $sw.Elapsed.TotalSeconds
    } else {
        foreach ($err in $jsErrors) {
            Write-Host ("  FAIL: " + $err) -ForegroundColor Red
        }
        Add-StageResult -Stage "2. JS Syntax" -Status "FAIL" -Details ("{0} error(s) in {1} files" -f $jsErrors.Count, $jsFiles.Count) -Seconds $sw.Elapsed.TotalSeconds
    }
}

# ---------------------------------------------------------------------------
# Stage 3: Intranet Offline Check (No External CDN Links)
# ---------------------------------------------------------------------------
Write-StageHeader "Stage 3/5: Intranet Offline Check"
$sw = [System.Diagnostics.Stopwatch]::StartNew()
$cdnPattern = 'cdnjs\.cloudflare\.com|fonts\.googleapis\.com|unpkg\.com|cdn\.jsdelivr\.net|stackpath\.bootstrapcdn\.com'
$offlineDirs = @(
    (Join-Path $AppRoot 'views'),
    (Join-Path $AppRoot 'assets'),
    (Join-Path $AppRoot 'web\css'),
    (Join-Path $AppRoot 'web\js'),
    (Join-Path $AppRoot 'web\layouts')
)
$cdnHits = New-Object System.Collections.Generic.List[string]
$scannedOfflineFiles = 0

foreach ($dir in $offlineDirs) {
    if (Test-Path $dir) {
        $files = Get-ChildItem -Path $dir -Recurse -File
        foreach ($f in $files) {
            $scannedOfflineFiles++
            $matchesFound = Select-String -Path $f.FullName -Pattern $cdnPattern -CaseSensitive:$false
            foreach ($m in $matchesFound) {
                $relPath = $f.FullName.Substring($RepoRoot.Length + 1)
                $cdnHits.Add(("{0}:{1}: {2}" -f $relPath, $m.LineNumber, $m.Line.Trim()))
            }
        }
    }
}
$sw.Stop()

if ($cdnHits.Count -eq 0) {
    Write-Host ("  PASS: 0 external CDN URLs in {0} files" -f $scannedOfflineFiles) -ForegroundColor Green
    Add-StageResult -Stage "3. Offline CDN Check" -Status "PASS" -Details ("{0} files clean" -f $scannedOfflineFiles) -Seconds $sw.Elapsed.TotalSeconds
} else {
    foreach ($hit in $cdnHits) {
        Write-Host ("  FAIL: " + $hit) -ForegroundColor Red
    }
    Add-StageResult -Stage "3. Offline CDN Check" -Status "FAIL" -Details ("{0} CDN reference(s)" -f $cdnHits.Count) -Seconds $sw.Elapsed.TotalSeconds
}

# ---------------------------------------------------------------------------
# Stage 4: Static Security Check
# ---------------------------------------------------------------------------
Write-StageHeader "Stage 4/5: Static Security Check"
$sw = [System.Diagnostics.Stopwatch]::StartNew()
$secErrors = New-Object System.Collections.Generic.List[string]

$gitCmd = Get-Command git -ErrorAction SilentlyContinue
$configFilesToScan = New-Object System.Collections.Generic.List[string]

if ($null -ne $gitCmd) {
    Push-Location $RepoRoot
    try {
        $trackedConfigs = & git ls-files "ias_uch_vnii/config/*.php" 2>$null
        if ($LASTEXITCODE -eq 0 -and $trackedConfigs) {
            foreach ($rel in $trackedConfigs) {
                $norm = ($rel.Trim()) -replace '\\', '/'
                if ($norm -and $norm -ne 'ias_uch_vnii/config/test.php') {
                    $abs = Join-Path $RepoRoot ($norm -replace '/', '\')
                    if (Test-Path $abs) {
                        $configFilesToScan.Add($abs)
                    }
                }
            }
        }

        # Verify sensitive local files are gitignored and not tracked
        $mustBeIgnored = @(
            'ias_uch_vnii/.env',
            'ias_uch_vnii/runtime/.local_keys.php'
        )
        foreach ($ignoreTarget in $mustBeIgnored) {
            & git check-ignore -q $ignoreTarget 2>$null
            if ($LASTEXITCODE -ne 0) {
                $secErrors.Add(("Not gitignored: " + $ignoreTarget))
            }
            $trackedCheck = & git ls-files $ignoreTarget 2>$null
            if ($trackedCheck) {
                $secErrors.Add(("Sensitive file is tracked in git: " + $ignoreTarget))
            }
        }

        $trackedSecretsLocal = & git ls-files "ias_uch_vnii/config/secrets-local.php" 2>$null
        if ($trackedSecretsLocal) {
            $secErrors.Add("Sensitive file is tracked in git: ias_uch_vnii/config/secrets-local.php")
        }
    } finally {
        Pop-Location
    }
}

if ($configFilesToScan.Count -eq 0) {
    Get-ChildItem -Path (Join-Path $AppRoot 'config') -Filter '*.php' -File | ForEach-Object {
        if ($_.Name -ne 'test.php' -and $_.Name -notlike '*-local.php') {
            $configFilesToScan.Add($_.FullName)
        }
    }
    $gitignorePath = Join-Path $RepoRoot '.gitignore'
    if (-not (Test-Path $gitignorePath)) {
        $secErrors.Add("Missing .gitignore at repository root")
    } else {
        $giContent = Get-Content -Path $gitignorePath -Raw
        if ($giContent -notmatch '(?m)^\.env\s*$' -and $giContent -notmatch '(?m)^ias_uch_vnii/\.env\s*$') {
            $secErrors.Add(".env is not listed in .gitignore")
        }
        if ($giContent -notmatch 'runtime/\.local_keys\.php') {
            $secErrors.Add("runtime/.local_keys.php is not listed in .gitignore")
        }
    }
}

$secretPatterns = @(
    @{ Name = 'Hardcoded cookieValidationKey'; Regex = '[''"]cookieValidationKey[''"]\s*=>\s*[''"][^''"]+[''"]' },
    @{ Name = 'Hardcoded DB password literal'; Regex = '[''"]password[''"]\s*=>\s*[''"][^''"]+[''"]' },
    @{ Name = 'Hardcoded DB_PASSWORD';         Regex = '(?:putenv\s*\(\s*[''"]|define\s*\(\s*[''"]|\$?DB_PASSWORD\s*=\s*[''"])(?:DB_PASSWORD=)?[^''"\s]+[''"]' },
    @{ Name = 'Hardcoded EQUIPMENT_SECRET_KEY'; Regex = '(?:putenv\s*\(\s*[''"]|define\s*\(\s*[''"]|\$?EQUIPMENT_SECRET_KEY\s*=\s*[''"])(?:EQUIPMENT_SECRET_KEY=)?[^''"\s]+[''"]' }
)

foreach ($cfgFile in $configFilesToScan) {
    $relCfg = $cfgFile.Substring($RepoRoot.Length + 1)
    foreach ($sp in $secretPatterns) {
        $hits = Select-String -Path $cfgFile -Pattern $sp.Regex
        foreach ($h in $hits) {
            $lineText = $h.Line.Trim()
            if ($lineText.StartsWith('//') -or $lineText.StartsWith('#') -or $lineText.StartsWith('*')) {
                continue
            }
            $secErrors.Add(("{0} in {1}:{2}" -f $sp.Name, $relCfg, $h.LineNumber))
        }
    }
}
$sw.Stop()

if ($secErrors.Count -eq 0) {
    Write-Host ("  PASS: {0} tracked config files & .gitignore rules verified" -f $configFilesToScan.Count) -ForegroundColor Green
    Add-StageResult -Stage "4. Static Security" -Status "PASS" -Details ("{0} configs clean" -f $configFilesToScan.Count) -Seconds $sw.Elapsed.TotalSeconds
} else {
    foreach ($err in $secErrors) {
        Write-Host ("  FAIL: " + $err) -ForegroundColor Red
    }
    Add-StageResult -Stage "4. Static Security" -Status "FAIL" -Details ("{0} finding(s)" -f $secErrors.Count) -Seconds $sw.Elapsed.TotalSeconds
}

# ---------------------------------------------------------------------------
# Stage 5: Automated Tests (Codeception unit + functional)
# ---------------------------------------------------------------------------
Write-StageHeader "Stage 5/5: Automated Tests (Codeception)"
if ($SkipTests) {
    Write-Host "  SKIP: -SkipTests switch specified" -ForegroundColor Yellow
    Add-StageResult -Stage "5. Codeception Tests" -Status "SKIP" -Details "-SkipTests" -Seconds 0
} else {
    $sw = [System.Diagnostics.Stopwatch]::StartNew()
    $codeceptBin = Join-Path $AppRoot 'vendor\codeception\codeception\codecept'
    if (-not (Test-Path $codeceptBin)) {
        $sw.Stop()
        Write-Host ("  FAIL: Codeception binary not found: " + $codeceptBin) -ForegroundColor Red
        Add-StageResult -Stage "5. Codeception Tests" -Status "FAIL" -Details "codecept missing" -Seconds $sw.Elapsed.TotalSeconds
    } else {
        Push-Location $AppRoot
        try {
            & php vendor\codeception\codeception\codecept run unit,functional --no-interaction
            $testExit = $LASTEXITCODE
        } finally {
            Pop-Location
        }
        $sw.Stop()

        if ($testExit -eq 0) {
            Write-Host "  PASS: unit and functional suites green" -ForegroundColor Green
            Add-StageResult -Stage "5. Codeception Tests" -Status "PASS" -Details "unit,functional" -Seconds $sw.Elapsed.TotalSeconds
        } else {
            Write-Host ("  FAIL: Codeception exited with code " + $testExit) -ForegroundColor Red
            Add-StageResult -Stage "5. Codeception Tests" -Status "FAIL" -Details ("exit code " + $testExit) -Seconds $sw.Elapsed.TotalSeconds
        }
    }
}

# ---------------------------------------------------------------------------
# Summary Table
# ---------------------------------------------------------------------------
Write-Host ""
Write-Host "=========================================================================" -ForegroundColor Cyan
Write-Host "                     IAS UTS Local CI Gate Summary                       " -ForegroundColor Cyan
Write-Host "=========================================================================" -ForegroundColor Cyan
Write-Host ("{0,-24} {1,-8} {2,-28} {3,10}" -f "Stage", "Status", "Details", "Time")
Write-Host ("{0,-24} {1,-8} {2,-28} {3,10}" -f ("-" * 24), ("-" * 8), ("-" * 28), ("-" * 10))

$hasFailure = $false
foreach ($row in $Results) {
    $color = 'White'
    if ($row.Status -eq 'PASS') { $color = 'Green' }
    elseif ($row.Status -eq 'SKIP') { $color = 'Yellow' }
    elseif ($row.Status -eq 'FAIL') {
        $color = 'Red'
        $hasFailure = $true
    }
    Write-Host ("{0,-24} {1,-8} {2,-28} {3,10}" -f $row.Stage, $row.Status, $row.Details, $row.Time) -ForegroundColor $color
}
Write-Host "=========================================================================" -ForegroundColor Cyan

if ($hasFailure) {
    Write-Host "RESULT: FAILED" -ForegroundColor Red
    exit 1
}

Write-Host "RESULT: PASSED" -ForegroundColor Green
exit 0
