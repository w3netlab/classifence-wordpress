#Requires -Version 7.0
<#
.SYNOPSIS
    Writes languages/classifence.pot, the template translators start from, with
    WP-CLI's make-pot in wp-env (which must be running).

.DESCRIPTION
    WordPress.org's translation site builds its own template from the released
    code; this copy is for translators working outside it and for checking
    that every string is translatable. With -Verify nothing is written: the
    script fails if the template is out of date (any string added, changed or
    removed since it was made). Dates and the generator line are ignored.

.EXAMPLE
    .\scripts\make-pot.ps1
.EXAMPLE
    .\scripts\make-pot.ps1 -Verify
#>
[CmdletBinding()]
param(
    [switch] $Verify
)

$ErrorActionPreference = 'Stop'
Set-Location (Join-Path $PSScriptRoot '..')

$target = 'languages/classifence.pot'
$output = if ($Verify) { 'build/classifence.pot' } else { $target }
New-Item -ItemType Directory -Force (Split-Path $output) | Out-Null

# Paths are inside wp-env, where the repository is wp-content/plugins/classifence.
$plugin = '/var/www/html/wp-content/plugins/classifence'
npx wp-env run cli wp i18n make-pot $plugin "$plugin/$output" --slug=classifence --domain=classifence `
    --exclude=vendor,node_modules,tests,docs,scripts,build,.github,.claude,.wordpress-org
if ($LASTEXITCODE -ne 0) { throw "make-pot failed (exit $LASTEXITCODE)." }

if ($Verify) {
    $ignore = '^"(POT-Creation-Date|X-Generator|PO-Revision-Date):'
    $want = Get-Content $output | Where-Object { $_ -notmatch $ignore }
    $have = if (Test-Path $target) { Get-Content $target | Where-Object { $_ -notmatch $ignore } } else { @() }
    $diff = Compare-Object $have $want
    Remove-Item $output
    if ($diff) {
        $diff | Select-Object -First 20 | ForEach-Object { Write-Host "$($_.SideIndicator) $($_.InputObject)" }
        throw "$target is out of date: run .\scripts\make-pot.ps1 and commit it."
    }
    Write-Host "$target is up to date." -ForegroundColor Green
} else {
    $count = (Select-String -Path $target -Pattern '^msgid "' | Measure-Object).Count - 1
    Write-Host "Wrote $target ($count strings)." -ForegroundColor Green
}
