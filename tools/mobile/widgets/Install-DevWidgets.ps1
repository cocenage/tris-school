# DEV widget installer. Only generated TRIS DEV Android projects are accepted.
param([Parameter(Mandatory=$true)][string]$AndroidRoot, [switch]$Update)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$settings = Join-Path $root 'settings.gradle'
$appGradle = Join-Path $root 'app\build.gradle'
if (!(Test-Path $settings) -or !(Test-Path $appGradle)) { throw 'Expected generated Gradle project not found.' }
$appText = [IO.File]::ReadAllText($appGradle)
if ($appText -notmatch 'applicationId\s+["'']eu\.trisservice\.academy\.dev["'']') { throw 'Refusing a non-DEV Android package.' }
$settingsText = [IO.File]::ReadAllText($settings)
$module = Join-Path $root 'tris-widgets'
$exists = Test-Path $module
if ($exists -and !$Update) { throw 'Existing widget module. Use -Update to back up and update the generated module.' }
if ($exists -and (!$settingsText.Contains("include ':tris-widgets'") -or !$appText.Contains("project(':tris-widgets')"))) { throw 'Existing module has unexpected Gradle integration.' }
if (!$exists -and ($settingsText -match 'tris-widgets' -or $appText -match 'tris-widgets')) { throw 'Existing widget Gradle integration requires manual review.' }
$activity = Join-Path $root 'app\src\main\java\eu\trisservice\academy\dev\MainActivity.java'
$plugin = Join-Path (Split-Path $activity) 'TrisWidgetPlugin.java'
$oldActivity = [IO.File]::ReadAllText($activity)
$registration = 'registerPlugin(TrisWidgetPlugin.class);'
$anchor = 'super.onCreate(savedInstanceState);'
if (!$oldActivity.Contains($registration) -and ([regex]::Matches($oldActivity, [regex]::Escape($anchor)).Count -ne 1)) { throw 'Unexpected MainActivity onCreate. Preserve existing code and register plugin manually.' }
if ((Test-Path $plugin) -and !$Update) { throw 'Existing widget plugin requires -Update.' }
$backup = Join-Path $env:TEMP ('tris-widgets-backup-' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $backup | Out-Null
Copy-Item $activity $backup
if (Test-Path $plugin) { Copy-Item $plugin $backup }
if ($exists) { Copy-Item $module -Destination $backup -Recurse }

if ($appText -notmatch '\bdependencies\s*\{') { throw 'Unexpected app dependencies block.' }
$utf8 = New-Object System.Text.UTF8Encoding($false)
$originalSettings = [IO.File]::ReadAllBytes($settings)
$originalApp = [IO.File]::ReadAllBytes($appGradle)
try {
    if ($exists) { Remove-Item $module -Recurse -Force }
    Copy-Item (Join-Path $PSScriptRoot 'android') -Destination $module -Recurse
    & (Join-Path $PSScriptRoot 'Prepare-SiteDesign.ps1') -Module $module
    if (!$exists) {
    [IO.File]::WriteAllText($settings, $settingsText + "`r`ninclude ':tris-widgets'`r`n", $utf8)
    $rx = New-Object System.Text.RegularExpressions.Regex('\bdependencies\s*\{')
    $replacement = "dependencies {`r`n    implementation project(':tris-widgets')"
    [IO.File]::WriteAllText($appGradle, $rx.Replace($appText, $replacement, 1), $utf8)
    }
    Copy-Item (Join-Path $PSScriptRoot 'bridge\TrisWidgetPlugin.java') -Destination $plugin -Force
    if (!$oldActivity.Contains($registration)) {
        [IO.File]::WriteAllText($activity, $oldActivity.Replace($anchor, $registration + [Environment]::NewLine + '        ' + $anchor), $utf8)
    }
} catch {
    [IO.File]::WriteAllBytes($settings, $originalSettings)
    [IO.File]::WriteAllBytes($appGradle, $originalApp)
    if (Test-Path $module) { Remove-Item $module -Recurse -Force }
    if ($exists) { Copy-Item (Join-Path $backup 'tris-widgets') -Destination $module -Recurse }
    Copy-Item (Join-Path $backup 'MainActivity.java') -Destination $activity -Force
    if (Test-Path (Join-Path $backup 'TrisWidgetPlugin.java')) { Copy-Item (Join-Path $backup 'TrisWidgetPlugin.java') -Destination $plugin -Force }
    elseif (Test-Path $plugin) { Remove-Item $plugin -Force }
    throw
}
Write-Host "DEV widgets installed. Backup: $backup"
Write-Host 'Build the existing debug app. No release integration.'
