<#
    Regenerate docs/triage/open-issues.md from the GitHub API.

    No GitHub CLI or token is needed for a public repository.
    Usage:
        powershell -ExecutionPolicy Bypass -File docs\triage\refresh.ps1
#>
[CmdletBinding()]
param(
    [string]$Repo = 'rosell-dk/webp-express'
)

$ErrorActionPreference = 'Stop'

$headers = @{
    'User-Agent' = 'webp-express-triage'
    'Accept'     = 'application/vnd.github+json'
}

$items = @()
for ($page = 1; $page -le 10; $page++) {
    $uri = "https://api.github.com/repos/$Repo/issues?state=open&per_page=100&page=$page&sort=created&direction=asc"
    # Note: in Windows PowerShell, @(Invoke-RestMethod ...) wraps the returned
    # array as a single item instead of enumerating it. Assign first, then wrap.
    $response = Invoke-RestMethod -Uri $uri -Headers $headers
    $batch = @($response)
    if ($batch.Count -eq 0) {
        break
    }
    $items += $batch
    if ($batch.Count -lt 100) {
        break
    }
}

$issues = @($items | Where-Object { -not $_.pull_request })
$prs    = @($items | Where-Object { $_.pull_request })

function Format-Date($value) {
    return ([datetime]$value).ToString('yyyy-MM-dd')
}

function Escape-Cell($value) {
    if ($null -eq $value) {
        return ''
    }
    return ([string]$value).Replace('|', '\|').Replace("`r", ' ').Replace("`n", ' ')
}

$lines = New-Object System.Collections.Generic.List[string]
$lines.Add('# Open issues - snapshot')
$lines.Add('')
$lines.Add("Generated $(Get-Date -Format 'yyyy-MM-dd') from [$Repo](https://github.com/$Repo). **Do not edit by hand.**")
$lines.Add('')
$lines.Add("Open issues: **$($issues.Count)** / open pull requests: **$($prs.Count)**")
$lines.Add('')
$lines.Add('This is a raw snapshot for reference. Priorities and dispositions live in [README.md](README.md).')
$lines.Add('')
$lines.Add('## Issues')
$lines.Add('')
$lines.Add('| # | Opened | Updated | Comments | Labels | Title |')
$lines.Add('| --- | --- | --- | --- | --- | --- |')
foreach ($i in ($issues | Sort-Object number)) {
    $labels = Escape-Cell ($i.labels.name -join ', ')
    $title = Escape-Cell $i.title
    $lines.Add("| #$($i.number) | $(Format-Date $i.created_at) | $(Format-Date $i.updated_at) | $($i.comments) | $labels | $title |")
}
$lines.Add('')
$lines.Add('## Pull requests')
$lines.Add('')
if ($prs.Count -eq 0) {
    $lines.Add('None.')
} else {
    $lines.Add('| # | Opened | Updated | Comments | Title |')
    $lines.Add('| --- | --- | --- | --- | --- |')
    foreach ($p in ($prs | Sort-Object number)) {
        $title = Escape-Cell $p.title
        $lines.Add("| #$($p.number) | $(Format-Date $p.created_at) | $(Format-Date $p.updated_at) | $($p.comments) | $title |")
    }
}
$lines.Add('')

$outPath = Join-Path $PSScriptRoot 'open-issues.md'
$encoding = New-Object System.Text.UTF8Encoding -ArgumentList $false
[System.IO.File]::WriteAllText($outPath, ($lines -join "`r`n"), $encoding)
Write-Host "Wrote $outPath ($($issues.Count) issues, $($prs.Count) pull requests)."
