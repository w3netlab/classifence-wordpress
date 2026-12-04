#Requires -Version 7.0
<#
.SYNOPSIS
    Copies the API contract (docs/openapi.yaml) from a classifence-api checkout.

.DESCRIPTION
    The plugin's tests check their fake API answers against
    docs/api-contract/openapi.yaml. Run this after the API changes, then run the
    tests: a failure shows what the plugin must follow.

.PARAMETER ApiRepo
    The classifence-api checkout. Default: the folder next to this repository.
#>
[CmdletBinding()]
param(
    [string] $ApiRepo = (Join-Path $PSScriptRoot '..' '..' 'classifence-api')
)

$ErrorActionPreference = 'Stop'
$source = Join-Path $ApiRepo 'docs' 'openapi.yaml'
if (-not (Test-Path $source)) {
    throw "No API contract at $source. Pass -ApiRepo with the classifence-api folder."
}
$target = Join-Path $PSScriptRoot '..' 'docs' 'api-contract'
Copy-Item $source (Join-Path $target 'openapi.yaml') -Force
$commit = (git -C $ApiRepo rev-parse --short HEAD).Trim()
$tag = (git -C $ApiRepo describe --tags --always HEAD).Trim()
Set-Content -Path (Join-Path $target 'SOURCE') -Value "w3netlab/classifence-api $commit ($tag) docs/openapi.yaml" -NoNewline:$false
Write-Host "Copied the API contract from $commit ($tag). Now run: composer test:unit"
