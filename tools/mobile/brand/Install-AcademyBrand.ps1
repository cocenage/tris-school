# Install the checked-in brand in either generated Android project.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$res = Join-Path $AndroidRoot 'app\src\main\res'
$manifest = Join-Path $AndroidRoot 'app\src\main\AndroidManifest.xml'
if (!(Test-Path $res -PathType Container) -or !(Test-Path $manifest -PathType Leaf)) {
    throw 'Expected Android application project.'
}
$source = Join-Path $PSScriptRoot 'res'
Get-ChildItem $source -Directory | ForEach-Object {
    $target = Join-Path $res $_.Name
    New-Item -ItemType Directory -Path $target -Force | Out-Null
    Get-ChildItem $_.FullName -File | ForEach-Object {
        Copy-Item $_.FullName -Destination $target -Force
    }
}
# Use new resource names so cached or local mipmap PNGs cannot win.
[xml]$xml = Get-Content $manifest -Raw
$ns = 'http://schemas.android.com/apk/res/android'
$application = $xml.SelectSingleNode('/manifest/application')
if (!$application) { throw 'Android application manifest node not found.' }
$application.SetAttribute('icon', $ns, '@mipmap/tris_academy_launcher')
$application.SetAttribute('roundIcon', $ns, '@mipmap/tris_academy_launcher')
$xml.Save($manifest)
Write-Host 'TRIS Academy: vector mark and independent adaptive background installed.'
