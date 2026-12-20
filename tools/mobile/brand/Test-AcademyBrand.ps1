$ErrorActionPreference = 'Stop'
# Isolated installer fixture; no real APK, phone, or application data touched.
$fixture = Join-Path ([IO.Path]::GetTempPath()) ('tris-brand-' + [guid]::NewGuid())
$brand = Join-Path $fixture 'brand'
$android = Join-Path $fixture 'android'
$res = Join-Path $android 'app\src\main\res'
$manifest = Join-Path $android 'app\src\main\AndroidManifest.xml'
$winter = Join-Path $brand 'winter'
$ns = 'http://schemas.android.com/apk/res/android'
try {
    New-Item -ItemType Directory -Path $res, $brand, $winter -Force | Out-Null
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'Install-AcademyBrand.ps1') -Destination $brand
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot 'res') -Destination $brand -Recurse
    Set-Content -LiteralPath $manifest -Value '<manifest xmlns:android="http://schemas.android.com/apk/res/android"><application android:icon="@mipmap/original"><activity android:name=".MainActivity" android:theme="@style/AppTheme.NoActionBarLaunch"><intent-filter><action android:name="android.intent.action.MAIN"/><category android:name="android.intent.category.LAUNCHER"/></intent-filter></activity></application></manifest>'
    $installer = Join-Path $brand 'Install-AcademyBrand.ps1'
    function Assert-Icon([string]$expected) {
        [xml]$m = Get-Content -LiteralPath $manifest -Raw
        $app = $m.SelectSingleNode('/manifest/application')
        foreach ($attr in 'icon','roundIcon') {
            if ($app.GetAttribute($attr, $ns) -ne $expected) { throw "Wrong $attr" }
        }
        if ($app.SelectNodes('activity').Count -ne 1 -or $app.SelectNodes('activity-alias').Count -ne 0) { throw 'Launcher activity changed' }
    }
    & $installer -AndroidRoot $android
    Assert-Icon '@mipmap/tris_academy_launcher'
    $repo = (Resolve-Path (Join-Path $PSScriptRoot '..\..\..')).Path
    Copy-Item -LiteralPath (Join-Path $repo 'public\images\avatar-placeholder.png') -Destination (Join-Path $winter 'light.png')
    $rejected = $false
    try { & $installer -AndroidRoot $android } catch { $rejected = $_.Exception.Message -like 'Winter launcher requires both*' }
    if (!$rejected) { throw 'Partial winter art was not rejected' }
    Assert-Icon '@mipmap/tris_academy_launcher'
    Copy-Item -LiteralPath (Join-Path $repo 'public\images\process.png') -Destination (Join-Path $winter 'dark.png')
    & $installer -AndroidRoot $android
    Assert-Icon '@mipmap/tris_academy_winter_tile'
    [xml]$tile = Get-Content -LiteralPath (Join-Path $res 'mipmap-anydpi-v26\tris_academy_winter_tile.xml') -Raw
    if ($tile.DocumentElement.Name -ne 'adaptive-icon' -or $tile.DocumentElement.foreground.GetAttribute('drawable', $ns) -ne '@drawable/tris_academy_winter_face') { throw 'Winter tile is not adaptive' }
    [xml]$face = Get-Content -LiteralPath (Join-Path $res 'drawable\tris_academy_winter_face.xml') -Raw
    if ($face.DocumentElement.GetAttribute('drawable', $ns) -ne '@mipmap/tris_academy_winter_launcher' -or $face.DocumentElement.GetAttribute('inset', $ns) -ne '14%') { throw 'Winter face has wrong framing' }
    foreach ($pair in @(@('light.png','mipmap-nodpi'),@('dark.png','mipmap-night-nodpi'))) {
        $src = Join-Path $winter $pair[0]
        $dst = Join-Path (Join-Path $res $pair[1]) 'tris_academy_winter_launcher.png'
        if ((Get-FileHash -LiteralPath $src).Hash -ne (Get-FileHash -LiteralPath $dst).Hash) { throw "Incorrect asset: $dst" }
    }
    Write-Host 'PASS: default icon, incomplete pair rejection, winter manifest and themed artwork.'
} finally {
    # Only remove the unique test directory, after resolving and checking its parent.
    if (Test-Path -LiteralPath $fixture) {
        $resolved = (Resolve-Path -LiteralPath $fixture).Path
        $expectedParent = (Resolve-Path -LiteralPath ([IO.Path]::GetTempPath())).Path.TrimEnd('\')
        if ((Split-Path -Parent $resolved).TrimEnd('\') -eq $expectedParent -and (Split-Path -Leaf $resolved) -like 'tris-brand-*') {
            Remove-Item -LiteralPath $resolved -Recurse -Force
        }
    }
}
