# Explicitly opt-in, USB-only DEV background transfer experiment.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$java = Join-Path $root 'app\src\main\java\eu\trisservice\academy\dev'
$main = Join-Path $java 'MainActivity.java'
$gradle = Join-Path $root 'app\build.gradle'
foreach ($file in @($main,$gradle)) {
    if (!(Test-Path $file)) { throw "Missing DEV file: $file" }
}
$g = [IO.File]::ReadAllText($gradle)
if ($g -notmatch 'applicationId\s+["'']eu\.trisservice\.academy\.dev["'']') {
    throw 'Background media experiment is restricted to the DEV package.'
}
$source = [IO.File]::ReadAllText($main)
$anchor = 'super.onCreate(savedInstanceState);'
$register = 'registerPlugin(TrisBackgroundMediaPlugin.class);'
if ([regex]::Matches($source, [regex]::Escape($anchor)).Count -ne 1) {
    throw 'Unexpected MainActivity onCreate.'
}
if (!$source.Contains($register)) {
    $source = $source.Replace($anchor, $register + [Environment]::NewLine + '        ' + $anchor)
}
$dependency = "implementation 'androidx.work:work-runtime:2.9.1'"
if (!$g.Contains($dependency)) {
    $rx = New-Object System.Text.RegularExpressions.Regex('\bdependencies\s*\{')
    if (!$rx.IsMatch($g)) { throw 'Unexpected app dependencies block.' }
    $g = $rx.Replace($g, "dependencies {" + [Environment]::NewLine + "    " + $dependency, 1)
}
$utf8 = New-Object System.Text.UTF8Encoding($false)
Get-ChildItem (Join-Path $PSScriptRoot 'android') -Filter '*.java' -File | ForEach-Object {
    [IO.File]::WriteAllText((Join-Path $java $_.Name), [IO.File]::ReadAllText($_.FullName), $utf8)
}
[IO.File]::WriteAllText($main,$source,$utf8)
[IO.File]::WriteAllText($gradle,$g,$utf8)
Write-Host 'Experimental DEV background media worker installed.'
