# Optional W.1 installer. Only generated TRIS DEV Android projects are accepted.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$settings = Join-Path $root 'settings.gradle'
$appGradle = Join-Path $root 'app\build.gradle'
if (!(Test-Path $settings) -or !(Test-Path $appGradle)) { throw 'Expected generated Gradle project not found.' }
$appText = [IO.File]::ReadAllText($appGradle)
if ($appText -notmatch 'applicationId\s+["'']eu\.trisservice\.academy\.dev["'']') { throw 'Refusing a non-DEV Android package.' }
$settingsText = [IO.File]::ReadAllText($settings)
$module = Join-Path $root 'tris-widgets'
if (Test-Path $module) { throw 'tris-widgets already exists. Review and update manually; no overwrite.' }
if ($settingsText -match 'tris-widgets' -or $appText -match 'tris-widgets') { throw 'Existing widget Gradle integration requires manual review.' }
if ($appText -notmatch '\bdependencies\s*\{') { throw 'Unexpected app dependencies block.' }
$utf8 = New-Object System.Text.UTF8Encoding($false)
$originalSettings = [IO.File]::ReadAllBytes($settings)
$originalApp = [IO.File]::ReadAllBytes($appGradle)
try {
    Copy-Item (Join-Path $PSScriptRoot 'android') -Destination $module -Recurse
    [IO.File]::WriteAllText($settings, $settingsText + "`r`ninclude ':tris-widgets'`r`n", $utf8)
    $rx = New-Object System.Text.RegularExpressions.Regex('\bdependencies\s*\{')
    $replacement = "dependencies {`r`n    implementation project(':tris-widgets')"
    [IO.File]::WriteAllText($appGradle, $rx.Replace($appText, $replacement, 1), $utf8)
} catch {
    [IO.File]::WriteAllBytes($settings, $originalSettings)
    [IO.File]::WriteAllBytes($appGradle, $originalApp)
    if (Test-Path $module) { Remove-Item $module -Recurse -Force }
    throw
}
Write-Host 'W.1 DEV widget scaffold installed. Build the existing debug app. No release integration.'
