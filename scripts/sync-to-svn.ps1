<#
.SYNOPSIS
    Syncs the plugin source into the WordPress.org SVN working copy (trunk + root assets).

.DESCRIPTION
    Automates the copy steps of docs/publishing-windows.md:
      1. svn up
      2. robocopy /MIR source -> trunk, with one explicit exclude list
      3. robocopy /MIR source/assets -> SVN root assets (artwork belongs next to trunk/tags)
      4. Prunes excluded dirs that robocopy leaves behind in trunk (docs, tests, vendor dev leftovers, ...)
      5. svn add --force for new files, svn delete for removed files
      6. Maps git file modes (100755) to svn:executable (Windows cannot carry
         the exec bit; see issue #641)
      7. Prints svn status for review

    It NEVER commits and NEVER tags. Review the status, then do the tag + commit
    yourself as described in docs/publishing-windows.md.

    Dry-run by default. Use -Apply to actually modify the SVN working copy.

.PARAMETER SvnPath
    Path to the SVN working copy (the folder containing trunk/, tags/, assets/).

.PARAMETER Apply
    Execute the sync. Without this switch, nothing is modified; robocopy runs
    with /L and the script only reports what would happen.

.EXAMPLE
    .\scripts\sync-to-svn.ps1            # dry-run
    .\scripts\sync-to-svn.ps1 -Apply     # do the sync (still no commit)

.NOTES
    Refs https://github.com/rosell-dk/webp-express/issues/640
    Robocopy exit codes 0-7 mean success; 8+ is a real error.
#>
[CmdletBinding()]
param(
    [string]$SvnPath = 'C:\code\webp-express-svn-repo\webp-express',
    [switch]$Apply
)

$ErrorActionPreference = 'Stop'

$SourcePath = Split-Path -Parent $PSScriptRoot
$TrunkPath = Join-Path $SvnPath 'trunk'
$AssetsPath = Join-Path $SvnPath 'assets'

# Names match at any depth (like rsync excludes), so these also cover
# vendor/rosell-dk/*/.github, vendor/.../docs, vendor/.../tests etc.
# IMPORTANT: 'test' (runtime fixtures) is NOT excluded, only 'tests' (PHPUnit).
$ExcludeDirs = @('.svn', '.git', '.github', '.vscode', '.phpunit.cache', 'vendor-dev', 'drafts', 'docs', 'tests', 'scripts', 'assets', 'docker')
$ExcludeFiles = @('composer.lock', 'composer.phar', '.gitignore', '.gitattributes', 'phpunit.xml.dist', 'phpunit.xml', 'phpcs.xml.dist', 'opencode.jsonc', 'wrangler.jsonc', 'AGENTS.md')

function Invoke-Robocopy($From, $To, [switch]$ListOnly)
{
    $roboArgs = @($From, $To, '/MIR', '/XD') + $ExcludeDirs + @('/XF') + $ExcludeFiles + @('/NP', '/NDL', '/R:2', '/W:2')
    if ($ListOnly) { $roboArgs += '/L' }
    & robocopy @roboArgs
    $code = $LASTEXITCODE
    if ($code -ge 8) {
        throw "robocopy failed with exit code $code ($From -> $To)"
    }
    Write-Host "robocopy exit code: $code (0-7 = success)"
}

# --- Sanity checks -----------------------------------------------------------

$pluginFile = Join-Path $SourcePath 'webp-express.php'
if (-not (Test-Path $pluginFile)) {
    throw "Cannot find webp-express.php in $SourcePath"
}
$versionMatch = Select-String -Path $pluginFile -Pattern '^\s*\*\s*Version:\s*(\S+)'
if (-not $versionMatch) { throw "Cannot read Version: from webp-express.php" }
$version = $versionMatch.Matches[0].Groups[1].Value
Write-Host "Plugin version: $version"

if (-not (Test-Path (Join-Path $SourcePath 'vendor\autoload.php'))) {
    throw "vendor/autoload.php missing. Run: composer install --no-dev --optimize-autoloader"
}
if (-not (Test-Path (Join-Path $SourcePath 'test'))) {
    throw "test/ (runtime fixtures) missing from source - refusing to sync"
}
if (-not (Test-Path (Join-Path $SvnPath '.svn'))) {
    throw "$SvnPath is not an SVN working copy. Checkout first: svn co https://plugins.svn.wordpress.org/webp-express/"
}
if (-not (Test-Path $TrunkPath)) {
    throw "Cannot find trunk/ in $SvnPath"
}

$stableMatch = Select-String -Path (Join-Path $SourcePath 'README.txt') -Pattern '^Stable tag:\s*(\S+)'
$stableTag = if ($stableMatch) { $stableMatch.Matches[0].Groups[1].Value } else { '(missing)' }
if ($stableTag -ne $version) {
    Write-Warning "README.txt Stable tag ($stableTag) differs from plugin version ($version). OK for a pre-release, otherwise fix it before committing."
}

# --- Executable bit guard (before anything is copied) --------------------------
# The bundled cwebp binaries must be executable in git. Both publishing
# channels depend on it: GitHub zips are generated from git modes, and the
# svn:executable mapping below reads them. Composer dist installs and Windows
# checkouts drop the bit (guarded by BundledBinariesExecutableTest too).
$gitModes = & git -C $SourcePath ls-files -s
$binPrefix = 'vendor/rosell-dk/webp-convert/src/Convert/Converters/Binaries/'
$badModes = @()
foreach ($line in $gitModes) {
    if ($line -match '^(\d{6})\s+\w+\s+\d+\t(.*)$') {
        if ($Matches[2].StartsWith($binPrefix) -and $Matches[1] -ne '100755') {
            $badModes += $Matches[2]
        }
    }
}
if ($badModes) {
    throw ("Bundled binaries are missing the exec bit in git (issue #641). Fix with:`n" +
        "  git update-index --chmod=+x <file>`nOffenders:`n  " + ($badModes -join "`n  "))
}

if (-not $Apply) {
    Write-Host "`n=== DRY RUN (use -Apply to execute; nothing is modified) ===`n"
}

# --- 1. svn up ---------------------------------------------------------------

if ($Apply) {
    Write-Host "`n=== svn up ==="
    & svn up $SvnPath
    if ($LASTEXITCODE -ne 0) { throw "svn up failed" }
}

# --- 2. Mirror source into trunk ----------------------------------------------

Write-Host "`n=== Sync trunk ==="
Invoke-Robocopy $SourcePath $TrunkPath -ListOnly:(-not $Apply)

# --- 3. Sync assets to the SVN root (NOT into trunk) ---------------------------

Write-Host "`n=== Sync assets (SVN root) ==="
Invoke-Robocopy (Join-Path $SourcePath 'assets') $AssetsPath -ListOnly:(-not $Apply)

# --- 4. Prune excluded dirs left behind in trunk --------------------------------
# robocopy /MIR does not delete destination dirs that match /XD, so trunk/docs,
# trunk/assets and vendor dev leftovers must be removed explicitly.

$pruneNames = $ExcludeDirs | Where-Object { $_ -ne '.svn' }
$pruneDirs = Get-ChildItem $TrunkPath -Recurse -Directory -Force |
    Where-Object { $pruneNames -contains $_.Name -and $_.FullName -notmatch '\\\.svn\\' }

if ($pruneDirs) {
    Write-Host "`n=== Excluded dirs present in trunk ==="
    foreach ($dir in $pruneDirs) {
        if (-not (Test-Path $dir.FullName)) { continue }   # already removed with a parent dir
        Write-Host "  $($dir.FullName)"
        if ($Apply) {
            # svn delete removes versioned dirs from disk and schedules the deletion.
            # Unversioned dirs (never committed) just get removed from disk.
            $prevEAP = $ErrorActionPreference
            $ErrorActionPreference = 'Continue'
            & svn delete --force $dir.FullName 2>&1 | Out-Null
            $deleted = ($LASTEXITCODE -eq 0)
            $ErrorActionPreference = $prevEAP
            if (-not $deleted -and (Test-Path $dir.FullName)) {
                Remove-Item -Recurse -Force $dir.FullName
            }
        }
    }
    if (-not $Apply) {
        Write-Host "  (would be svn-deleted / removed with -Apply)"
    }
}

# --- Executable bits: git modes -> svn:executable ------------------------------
# Windows cannot represent the exec bit: robocopy does not carry it, and svn add
# on Windows does not set svn:executable. Git is the authority (upstream
# webp-convert commits the cwebp binaries as 100755). Issue #641.
$exeFiles = @()
$exeLines = $gitModes | Where-Object { $_ -match '^100755\s' }
foreach ($line in $exeLines) {
    $rel = ($line -split "`t", 2)[1]
    if (Test-Path (Join-Path $TrunkPath ($rel -replace '/', '\'))) {
        $exeFiles += $rel
    }
}
if ($exeFiles) {
    Write-Host "`n=== Executable files (git 100755 -> svn:executable) ==="
    foreach ($rel in $exeFiles) {
        Write-Host "  $rel"
    }
    if (-not $Apply) {
        Write-Host "  (would get svn:executable with -Apply)"
    }
}

if (-not $Apply) {
    Write-Host "`n=== DRY RUN complete. Re-run with -Apply to sync. ==="
    exit 0
}

# --- 5. Stage adds and deletions ------------------------------------------------

Write-Host "`n=== svn add (new files) ==="
& svn add --force $TrunkPath $AssetsPath --quiet
if ($LASTEXITCODE -ne 0) { throw "svn add failed" }

Write-Host "`n=== svn delete (removed files) ==="
$missing = & svn status $SvnPath | Where-Object { $_ -match '^!' }
foreach ($line in $missing) {
    $path = $line -replace '^!\s+', ''
    Write-Host "  D $path"
    & svn delete $path
    if ($LASTEXITCODE -ne 0) { throw "svn delete failed for $path" }
}

# Executable bits (after svn add, so new files are versioned and can take props).
# The value '*' must come from a file (-F): this svn build expands a bare '*'
# argument against the current directory (CRT wildcarding), which breaks propset.
$exeValFile = Join-Path $env:TEMP 'svn-executable-value.txt'
Set-Content -Path $exeValFile -Value '*' -NoNewline
foreach ($rel in $exeFiles) {
    $target = Join-Path $TrunkPath ($rel -replace '/', '\')
    & svn propset svn:executable -F $exeValFile $target | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "svn propset svn:executable failed for $target" }
}
Remove-Item $exeValFile -Force

# --- 6. Verify and report --------------------------------------------------------

foreach ($required in @('webp-express.php', 'vendor\autoload.php', 'test')) {
    if (-not (Test-Path (Join-Path $TrunkPath $required))) {
        throw "Post-sync check failed: trunk/$required is missing!"
    }
}
foreach ($forbidden in @('tests', 'docs', 'assets', 'phpunit.xml.dist', 'composer.lock')) {
    if (Test-Path (Join-Path $TrunkPath $forbidden)) {
        throw "Post-sync check failed: trunk/$forbidden should not be there!"
    }
}
foreach ($rel in $exeFiles) {
    $target = Join-Path $TrunkPath ($rel -replace '/', '\')
    $prop = & svn propget svn:executable $target
    if ($prop -ne '*') {
        throw "Post-sync check failed: svn:executable missing on $rel"
    }
}

Write-Host "`n=== svn status ==="
& svn status $SvnPath

Write-Host "`nSync done (version $version). Nothing has been committed."
Write-Host "Next steps (see docs/publishing-windows.md):"
Write-Host "  1. Review the status above - it should NOT contain a long list of files"
Write-Host "  2. svn cp trunk tags/$version"
Write-Host "  3. svn ci -m '$version'"
