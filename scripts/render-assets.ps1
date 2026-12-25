#Requires -Version 7.0
<#
.SYNOPSIS
    Renders the WordPress.org banner and icon PNGs in .wordpress-org/ from
    .wordpress-org/source/ with headless Microsoft Edge (or Chrome).

.DESCRIPTION
    banner-772x250.png and banner-1544x500.png come from source/banner.html,
    icon-128x128.png and icon-256x256.png from source/icon.svg, the still logo.
    icon.svg is a copy of animated/icon.svg, whose first frame is that logo
    (WordPress.org and wp-admin show icon.svg before any PNG).
    These files go to the plugin's SVN assets folder, never into the zip.
    Screenshots are taken separately (scripts/screenshots.mjs).

.EXAMPLE
    .\scripts\render-assets.ps1
#>
[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$out = Join-Path $root '.wordpress-org'
$src = Join-Path $out 'source'

$browser = @(
    "${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe",
    "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe",
    "$env:ProgramFiles\Google\Chrome\Application\chrome.exe"
) | Where-Object { Test-Path $_ } | Select-Object -First 1
if (-not $browser) { throw 'Neither Edge nor Chrome was found.' }

$profileDir = Join-Path ([IO.Path]::GetTempPath()) "classifence-render-$PID"

function Save-Shot([string] $page, [int] $width, [int] $height, [int] $scale, [string] $file) {
    $target = Join-Path $out $file
    if (Test-Path $target) { Remove-Item $target }
    $url = [Uri]::new($page).AbsoluteUri
    & $browser --headless=new --disable-gpu --hide-scrollbars --no-first-run "--user-data-dir=$profileDir" --default-background-color=00000000 `
        "--force-device-scale-factor=$scale" "--window-size=$width,$height" "--screenshot=$target" $url 2>$null | Out-Null
    for ($i = 0; $i -lt 50 -and -not (Test-Path $target); $i++) { Start-Sleep -Milliseconds 200 }
    if (-not (Test-Path $target)) { throw "The browser did not write $file." }
    Write-Host "Wrote .wordpress-org/$file"
}

try {
    $banner = Join-Path $src 'banner.html'
    Save-Shot $banner 772 250 1 'banner-772x250.png'
    Save-Shot $banner 772 250 2 'banner-1544x500.png'

    # The icon: the SVG on a page of exactly its size.
    $iconPage = Join-Path $profileDir 'icon.html'
    New-Item -ItemType Directory -Force $profileDir | Out-Null
    $svg = Get-Content -Raw (Join-Path $src 'icon.svg')
    Set-Content $iconPage "<!DOCTYPE html><html><body style=`"margin:0;background:transparent`"><div style=`"width:128px;height:128px`">$($svg -replace 'width=`"256`" height=`"256`"', 'width="128" height="128"')</div></body></html>"
    Save-Shot $iconPage 128 128 1 'icon-128x128.png'
    Save-Shot $iconPage 128 128 2 'icon-256x256.png'
    Copy-Item (Join-Path $out 'animated/icon.svg') (Join-Path $out 'icon.svg') -Force
    Write-Host 'Wrote .wordpress-org/icon.svg'
} finally {
    Remove-Item -Recurse -Force $profileDir -ErrorAction SilentlyContinue
}
