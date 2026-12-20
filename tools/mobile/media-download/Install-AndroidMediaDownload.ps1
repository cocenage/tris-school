# Install launcher-independent download support in explicitly selected Android flavor.
param([Parameter(Mandatory=$true)][string]$AndroidRoot, [switch]$ReleasePreview)
$ErrorActionPreference = 'Stop'
$package = if ($ReleasePreview) { 'eu.trisservice.academy' } else { 'eu.trisservice.academy.dev' }
$java = Join-Path $AndroidRoot ('app\src\main\java\' + $package.Replace('.', '\'))
$main = Join-Path $java 'MainActivity.java'
$gradle = Join-Path $AndroidRoot 'app\build.gradle'
if (!(Test-Path $main) -or !(Test-Path $gradle)) { throw 'Expected Android app project.' }
if ([IO.File]::ReadAllText($gradle) -notmatch ('applicationId\s+["'']' + [regex]::Escape($package) + '["'']')) { throw 'Android flavor mismatch.' }
$activity = [IO.File]::ReadAllText($main)
$anchor = if ($ReleasePreview) { 'super.onCreate(state);' } else { 'super.onCreate(savedInstanceState);' }
if ([regex]::Matches($activity, [regex]::Escape($anchor)).Count -ne 1) { throw 'Unexpected MainActivity onCreate.' }
$install = 'TrisMediaDownload.install(getBridge().getWebView());'
if (!$activity.Contains($install)) { $activity = $activity.Replace($anchor, $anchor + [Environment]::NewLine + '        ' + $install) }
$source = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'android\TrisMediaDownload.java'))
if ($ReleasePreview) { $source = $source.Replace('package eu.trisservice.academy.dev;', 'package eu.trisservice.academy;') }
$utf8 = [Text.UTF8Encoding]::new($false)
[IO.File]::WriteAllText((Join-Path $java 'TrisMediaDownload.java'), $source, $utf8)
[IO.File]::WriteAllText($main, $activity, $utf8)
Write-Host "TRIS authenticated media downloads installed for $package."
