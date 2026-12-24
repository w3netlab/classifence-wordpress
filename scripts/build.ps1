#Requires -Version 7.0
<#
.SYNOPSIS
    Builds the release zip, build/classifence-<version>.zip, the file uploaded
    to WordPress.org.

.DESCRIPTION
    Takes only files tracked by Git (so nothing local, ignored or secret can get
    in), leaves out what .distignore lists, refuses anything that looks like a
    credential, and checks that the version agrees in classifence.php
    (header and CLASSIFENCE_VERSION) and readme.txt (Stable tag). The zip holds
    one folder, classifence/, as WordPress expects.

    With -Check it then runs WordPress.org's Plugin Check on the built folder
    (not on the working tree) in wp-env, which must be running.

.EXAMPLE
    .\scripts\build.ps1
.EXAMPLE
    .\scripts\build.ps1 -Check
#>
[CmdletBinding()]
param(
    [switch] $Check
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $root
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

# The version must agree everywhere WordPress reads it.
$main = Get-Content -Raw 'classifence.php'
$readme = Get-Content -Raw 'readme.txt'
$header = [regex]::Match($main, '(?m)^\s*\*\s*Version:\s*(\S+)').Groups[1].Value
$constant = [regex]::Match($main, "define\(\s*'CLASSIFENCE_VERSION',\s*'([^']+)'").Groups[1].Value
$stable = [regex]::Match($readme, '(?m)^Stable tag:\s*(\S+)').Groups[1].Value
if (-not $header -or $header -ne $constant -or $header -ne $stable) {
    throw "Versions disagree: header '$header', CLASSIFENCE_VERSION '$constant', readme Stable tag '$stable'."
}
if ($readme -notmatch "(?m)^= $([regex]::Escape($header)) \(\d{4}-\d{2}-\d{2}\) =") {
    throw "readme.txt has no changelog entry with its release date, '= $header (YYYY-MM-DD) ='."
}

# .distignore: '/x' is a path from the root (a file or a folder); 'x' is a file
# or folder name anywhere.
$rules = Get-Content '.distignore' | ForEach-Object { $_.Trim() } | Where-Object { $_ -and -not $_.StartsWith('#') }
function Test-Excluded([string] $path) {
    $parts = $path.Split('/')
    foreach ($rule in $rules) {
        if ($rule.StartsWith('/')) {
            $r = $rule.TrimStart('/').TrimEnd('/')
            if ($path -eq $r -or $path.StartsWith("$r/")) { return $true }
        } elseif ($parts -contains $rule.TrimEnd('/')) {
            return $true
        }
    }
    return $false
}

# A last guard: these never ship, whatever .distignore says (AGENTS.md).
$forbidden = '(^|/)(\.env(\..*)?|\.secrets|secrets|auth\.json)(/|$)|\.(pem|key|p12|pfx)$|credentials[^/]*\.json$'

$tracked = git -c core.quotepath=off ls-files
if ($LASTEXITCODE -ne 0) { throw 'git ls-files failed.' }
$files = @($tracked | Where-Object { -not (Test-Excluded $_) } | Sort-Object)
$bad = @($files | Where-Object { $_ -match $forbidden -and $_ -ne '.env.example' })
if ($bad.Count -gt 0) { throw "Refusing to package: $($bad -join ', ')" }
foreach ($required in 'classifence.php', 'readme.txt', 'uninstall.php', 'LICENSE') {
    if ($files -notcontains $required) { throw "$required is missing from the package." }
}
$changes = git status --porcelain -- $files
if ($changes) { Write-Warning "Uncommitted changes in packaged files; the zip has the working copy:`n$($changes -join "`n")" }

# Copy to build/classifence/ (Plugin Check reads this folder) and zip it.
$build = Join-Path $root 'build'
$folder = Join-Path $build 'classifence'
$zip = Join-Path $build "classifence-$header.zip"
if (Test-Path $folder) { Remove-Item -Recurse -Force $folder }
if (Test-Path $zip) { Remove-Item -Force $zip }
New-Item -ItemType Directory -Force $folder | Out-Null

$archive = [System.IO.Compression.ZipFile]::Open($zip, 'Create')
try {
    foreach ($file in $files) {
        $target = Join-Path $folder $file
        New-Item -ItemType Directory -Force (Split-Path $target) | Out-Null
        Copy-Item -LiteralPath (Join-Path $root $file) -Destination $target
        # Forward slashes, as zip requires; a fixed time keeps rebuilds identical.
        $entry = $archive.CreateEntry("classifence/$file", 'Optimal')
        $entry.LastWriteTime = [DateTimeOffset]::new(2026, 1, 1, 0, 0, 0, [TimeSpan]::Zero)
        $out = $entry.Open()
        try {
            $bytes = [System.IO.File]::ReadAllBytes((Join-Path $root $file))
            $out.Write($bytes, 0, $bytes.Length)
        } finally {
            $out.Dispose()
        }
    }
} finally {
    $archive.Dispose()
}

$size = [math]::Round((Get-Item $zip).Length / 1KB)
Write-Host "Built build/classifence-$header.zip: $($files.Count) files, $size KB." -ForegroundColor Green

if ($Check) {
    Write-Host "`n== Plugin Check on the built folder" -ForegroundColor Cyan
    # The repository is mapped to wp-content/plugins/classifence in wp-env.
    npx wp-env run cli wp plugin check /var/www/html/wp-content/plugins/classifence/build/classifence --slug=classifence --format=table
    if ($LASTEXITCODE -ne 0) { throw "Plugin Check failed (exit $LASTEXITCODE)." }
}
