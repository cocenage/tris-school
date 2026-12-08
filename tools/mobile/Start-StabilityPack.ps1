# One reproducible entry point for the complete TRIS Academy DEV package.
# Run from a child PowerShell. No production deployment or database reset.
param(
    [switch]$AllowScreenshots,
    [ValidateRange(0,2147483647)][int]$DemoUserId = 0,
    [switch]$CompactPulse
)
$ErrorActionPreference = 'Stop'
Set-Location (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$branch = [string](git rev-parse --abbrev-ref HEAD)
if ($LASTEXITCODE -ne 0 -or $branch -ne 'feature/tris-1.1-stability') {
    throw 'Switch to feature/tris-1.1-stability before running the full pack.'
}
$changes = @(git status --porcelain --untracked-files=no)
if ($LASTEXITCODE -ne 0 -or $changes.Count -gt 0) {
    throw 'Tracked local changes detected. Commit or stash them before building; nothing was overwritten.'
}
if ($CompactPulse -and $DemoUserId -lt 1) { throw 'CompactPulse requires an explicit local DemoUserId.' }
Write-Host "TRIS Academy full DEV pack @ $(git rev-parse HEAD)"
$arguments = @{
    NativeTelegram = $true
    Widgets = $true
    NativeMediaPicker = $true
    PersonalMonitor = $true
    BackgroundMedia = $true
    AllowScreenshots = [bool]$AllowScreenshots
    DemoUserId = $DemoUserId
    CompactPulse = [bool]$CompactPulse
}
& (Join-Path $PSScriptRoot 'Start-Dev.ps1') @arguments
