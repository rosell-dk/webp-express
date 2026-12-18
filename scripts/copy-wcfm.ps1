<#
.SYNOPSIS
    Copies a webp-convert-filemanager (WCFM) build into lib/wcfm and updates WCFMPage.php.

.DESCRIPTION
    Automates the manual copy steps formerly written as a Linux bash snippet in
    docs/development.md ("Copying WCFM"):

      1. Reads the Vite build from <BuildPath>\assets
      2. Validates that exactly one index*.js and one index*.css exist
         (a vendor*.js bundle is copied when the build has one)
      3. Removes stale index/vendor bundles from lib/wcfm (wcfm-options.js is kept)
      4. Copies the new bundles
      5. Rewrites the hashed script/style references in lib/classes/WCFMPage.php
      6. Verifies the result and prints the next git commands

    Dry-run by default. It NEVER commits. Use -Apply to modify files.

.PARAMETER BuildPath
    Vite output folder. Defaults to the sibling checkout:
    ..\webp-convert-filemanager\dist

.PARAMETER FileManagerPath
    webp-convert-filemanager checkout used by -Build.
    Defaults to the parent folder of BuildPath.

.PARAMETER Build
    Run `pnpm build` in FileManagerPath before copying.

.PARAMETER Apply
    Execute the copy and the WCFMPage.php update. Without it, the script only
    reports what would change.

.EXAMPLE
    .\scripts\copy-wcfm.ps1

    Dry-run against the default dist folder.

.EXAMPLE
    .\scripts\copy-wcfm.ps1 -Apply

    Copy the latest build and update WCFMPage.php.

.EXAMPLE
    .\scripts\copy-wcfm.ps1 -Build -Apply

    Build the file manager with pnpm, then copy it.

.EXAMPLE
    .\scripts\copy-wcfm.ps1 -BuildPath C:\code\webp-convert-filemanager\build -Apply

    Copy from a non-default output folder.

.NOTES
    Refs https://github.com/rosell-dk/webp-express/issues/644
    dist/index.html and the favicon are intentionally not copied: WebP Express
    enqueues the JS/CSS bundles directly from WCFMPage.php.
#>
[CmdletBinding()]
param(
    [string]$BuildPath,
    [string]$FileManagerPath,
    [switch]$Build,
    [switch]$Apply
)

$ErrorActionPreference = 'Stop'

$RepoPath = Split-Path -Parent $PSScriptRoot
$WcfmPath = Join-Path $RepoPath 'lib\wcfm'
$WcfmPagePath = Join-Path $RepoPath 'lib\classes\WCFMPage.php'

if (-not $BuildPath) {
    $BuildPath = Join-Path (Split-Path -Parent $RepoPath) 'webp-convert-filemanager\dist'
}
if (-not $FileManagerPath) {
    $FileManagerPath = Split-Path -Parent $BuildPath
}

# --- Sanity checks -----------------------------------------------------------

foreach ($required in @($WcfmPath, $WcfmPagePath)) {
    if (-not (Test-Path $required)) {
        throw "Missing $required - is this the WebP Express repository?"
    }
}

if ($Build) {
    if (-not (Test-Path (Join-Path $FileManagerPath 'package.json'))) {
        throw "-Build needs a webp-convert-filemanager checkout. No package.json in $FileManagerPath (use -FileManagerPath)."
    }
    if (-not (Get-Command pnpm -ErrorAction SilentlyContinue)) {
        throw "pnpm not found on PATH. Install it, or build yourself and omit -Build."
    }
    Write-Host "`n=== Build WCFM ($FileManagerPath) ==="
    Push-Location $FileManagerPath
    try {
        & pnpm build
        if ($LASTEXITCODE -ne 0) {
            throw "pnpm build failed with exit code $LASTEXITCODE"
        }
    } finally {
        Pop-Location
    }
}

if (-not (Test-Path $BuildPath)) {
    throw "Build folder not found: $BuildPath`nRun 'pnpm build' in the file manager checkout (Vite writes to dist\), or pass -BuildPath."
}
$AssetsPath = Join-Path $BuildPath 'assets'
if (-not (Test-Path $AssetsPath)) {
    throw "No assets\ folder in $BuildPath - is this a Vite build output?"
}

# --- Locate bundles ----------------------------------------------------------

function Get-Bundle([string]$Pattern) {
    @(Get-ChildItem -Path $AssetsPath -File -Filter $Pattern |
        Where-Object { $_.Name -notlike '*.map' })
}

$jsBundles = Get-Bundle 'index*.js'
$cssBundles = Get-Bundle 'index*.css'
$vendorBundles = Get-Bundle 'vendor*.js'

if ($jsBundles.Count -ne 1) {
    throw "Expected exactly one index*.js in $AssetsPath, found $($jsBundles.Count). Clean the build folder and rebuild."
}
if ($cssBundles.Count -ne 1) {
    throw "Expected exactly one index*.css in $AssetsPath, found $($cssBundles.Count). Clean the build folder and rebuild."
}
if ($vendorBundles.Count -gt 1) {
    throw "Found $($vendorBundles.Count) vendor*.js bundles in $AssetsPath. WCFMPage.php only references one; copy them manually or extend this script."
}

$newBundles = @($jsBundles) + @($cssBundles) + @($vendorBundles)
$newNames = @($newBundles | ForEach-Object { $_.Name })
$jsName = $jsBundles[0].Name
$cssName = $cssBundles[0].Name
$vendorName = $null
if ($vendorBundles.Count -eq 1) {
    $vendorName = $vendorBundles[0].Name
}

# A bundle may import sibling chunks (the old build had vendor.*.js next to
# index.*.js). Make sure every referenced chunk is either copied or already
# present in lib/wcfm, so we never ship a bundle with a dangling import.
$missingChunks = @()
foreach ($bundle in (@($jsBundles) + @($vendorBundles))) {
    $text = Get-Content -Path $bundle.FullName -Raw
    $matches = [regex]::Matches($text, '["'']\./([^"'']+\.(?:js|css))["'']')
    foreach ($match in $matches) {
        $chunk = $match.Groups[1].Value
        if (($newNames -notcontains $chunk) -and -not (Test-Path (Join-Path $WcfmPath $chunk))) {
            $missingChunks += "$($bundle.Name) imports $chunk"
        }
    }
}
if ($missingChunks) {
    throw ("The build references chunks that would not be copied:`n  " +
        ($missingChunks -join "`n  ") +
        "`nExtend this script to copy them, or rebuild as a single bundle.")
}

# --- Work out what changes ---------------------------------------------------

# Only Vite-generated bundles are managed; wcfm-options.js is hand-written.
$existingBundles = @(Get-ChildItem -Path $WcfmPath -File |
    Where-Object { $_.Name -match '^(index|vendor).*\.(js|css)(\.map)?$' })
$staleBundles = @($existingBundles | Where-Object { $newNames -notcontains $_.Name })

$content = Get-Content -Path $WcfmPagePath -Raw
$jsPattern = '\bindex[^"''\s]+\.js'
$cssPattern = '\bindex[^"''\s]+\.css'
$jsMatches = @([regex]::Matches($content, $jsPattern) | ForEach-Object { $_.Value } | Select-Object -Unique)
$cssMatches = @([regex]::Matches($content, $cssPattern) | ForEach-Object { $_.Value } | Select-Object -Unique)

if (-not $jsMatches) {
    throw "WCFMPage.php has no index*.js reference to update."
}
if (-not $cssMatches) {
    throw "WCFMPage.php has no index*.css reference to update."
}

$newContent = [regex]::Replace($content, $jsPattern, $jsName.Replace('$', '$$'))
$newContent = [regex]::Replace($newContent, $cssPattern, $cssName.Replace('$', '$$'))

# --- Report ------------------------------------------------------------------

Write-Host "`n=== WCFM build ==="
Write-Host "  Assets: $AssetsPath"
Write-Host "  JS:     $jsName"
Write-Host "  CSS:    $cssName"
if ($vendorName) {
    Write-Host "  Vendor: $vendorName"
} else {
    Write-Host "  Vendor: (none in this build)"
}

Write-Host "`n=== lib/wcfm ==="
foreach ($bundle in $newBundles) {
    Write-Host "  copy:   $($bundle.Name)"
}
if ($staleBundles) {
    foreach ($stale in $staleBundles) {
        Write-Host "  remove: $($stale.Name)"
    }
} else {
    Write-Host "  remove: (nothing stale)"
}

Write-Host "`n=== lib/classes/WCFMPage.php ==="
$jsChanges = @($jsMatches | Where-Object { $_ -ne $jsName })
$cssChanges = @($cssMatches | Where-Object { $_ -ne $cssName })
foreach ($old in $jsChanges) {
    Write-Host "  $old -> $jsName"
}
foreach ($old in $cssChanges) {
    Write-Host "  $old -> $cssName"
}
if (-not $jsChanges -and -not $cssChanges) {
    Write-Host "  already up to date"
}

if (-not $Apply) {
    Write-Host "`nDry run: nothing changed. Re-run with -Apply to copy and update."
    exit 0
}

# --- Apply -------------------------------------------------------------------

foreach ($bundle in $newBundles) {
    Copy-Item -Path $bundle.FullName -Destination (Join-Path $WcfmPath $bundle.Name) -Force
}
foreach ($stale in $staleBundles) {
    Remove-Item -Path $stale.FullName -Force
}
if ($newContent -ne $content) {
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($WcfmPagePath, $newContent, $utf8NoBom)
}

# --- Verify ------------------------------------------------------------------

foreach ($bundle in $newBundles) {
    if (-not (Test-Path (Join-Path $WcfmPath $bundle.Name))) {
        throw "Post-copy check failed: $($bundle.Name) is missing from lib/wcfm."
    }
}
foreach ($staleName in ($staleBundles | ForEach-Object { $_.Name })) {
    if (Test-Path (Join-Path $WcfmPath $staleName)) {
        throw "Post-copy check failed: $staleName was not removed from lib/wcfm."
    }
}
$written = Get-Content -Path $WcfmPagePath -Raw
if ($written -notmatch [regex]::Escape($jsName)) {
    throw "Post-copy check failed: $jsName is not referenced in WCFMPage.php."
}
if ($written -notmatch [regex]::Escape($cssName)) {
    throw "Post-copy check failed: $cssName is not referenced in WCFMPage.php."
}

Write-Host "`nDone. Nothing has been committed. Review with:"
Write-Host "  git status --short -- lib/wcfm lib/classes/WCFMPage.php"
Write-Host "  git diff -- lib/classes/WCFMPage.php"
