#Requires -Version 7.0
<#
.SYNOPSIS
    Runs every check the CI runs: coding standards, static analysis, unit tests,
    the agent hook's tests and, with -Integration, the WordPress tests in wp-env,
    the translation template check and the release zip with Plugin Check.

.EXAMPLE
    .\scripts\check.ps1
.EXAMPLE
    .\scripts\check.ps1 -Integration
#>
[CmdletBinding()]
param(
    [switch] $Integration
)

$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

function Invoke-Step([string] $Name, [scriptblock] $Command) {
    Write-Host "`n== $Name" -ForegroundColor Cyan
    & $Command
    if ($LASTEXITCODE -ne 0) {
        throw "$Name failed (exit $LASTEXITCODE)."
    }
}

if (-not (Test-Path 'vendor')) { Invoke-Step 'composer install' { composer install --no-interaction --no-progress } }
Invoke-Step 'Coding standards (PHPCS)' { composer lint }
Invoke-Step 'Static analysis (PHPStan)' { composer analyse }
Invoke-Step 'Unit tests' { composer test:unit }
Invoke-Step 'Script tests' { node --test "tests/js/*.test.mjs" }
Invoke-Step 'Agent hook tests' { node --test .claude/hooks/protect-secrets.test.mjs }

if ($Integration) {
    if (-not (Test-Path 'node_modules')) { Invoke-Step 'npm install' { npm install --no-fund --no-audit } }
    Invoke-Step 'Start WordPress (wp-env)' { npx wp-env start }
    Invoke-Step 'Integration tests' { npm run test:integration }
    Invoke-Step 'Translation template' { ./scripts/make-pot.ps1 -Verify }
    Invoke-Step 'Release zip and Plugin Check' { ./scripts/build.ps1 -Check }
}

Write-Host "`nAll checks passed." -ForegroundColor Green
