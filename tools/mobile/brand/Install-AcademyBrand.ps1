# Install the checked-in brand in either generated Android project.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$res = Join-Path $AndroidRoot 'app\src\main\res'
$manifest = Join-Path $AndroidRoot 'app\src\main\AndroidManifest.xml'
if (!(Test-Path $res -PathType Container) -or !(Test-Path $manifest -PathType Leaf)) {
    throw 'Expected Android application project.'
}
# The winter launcher art is optional as a pair; the regular mark remains
# the fallback between seasons. Android resolves the night-qualified resource
# from the system UI mode without renaming or disabling launcher activities.
$winter = Join-Path $PSScriptRoot 'winter'
$winterLight = Join-Path $winter 'light.png'
$winterDark = Join-Path $winter 'dark.png'
$hasLight = Test-Path $winterLight -PathType Leaf
$hasDark = Test-Path $winterDark -PathType Leaf
if ($hasLight -ne $hasDark) {
    throw 'Winter launcher requires both winter/light.png and winter/dark.png.'
}
$launcherIcon = '@mipmap/tris_academy_launcher'
$source = Join-Path $PSScriptRoot 'res'
Get-ChildItem $source -Directory | ForEach-Object {
    $target = Join-Path $res $_.Name
    New-Item -ItemType Directory -Path $target -Force | Out-Null
    Get-ChildItem $_.FullName -File | ForEach-Object {
        Copy-Item $_.FullName -Destination $target -Force
    }
}
if ($hasLight -and $hasDark) {
    $lightRes = Join-Path $res 'mipmap-nodpi'
    $darkRes = Join-Path $res 'mipmap-night-nodpi'
    New-Item -ItemType Directory -Path $lightRes, $darkRes -Force | Out-Null
    Copy-Item -LiteralPath $winterLight -Destination (Join-Path $lightRes 'tris_academy_winter_launcher.png') -Force
    Copy-Item -LiteralPath $winterDark -Destination (Join-Path $darkRes 'tris_academy_winter_launcher.png') -Force
    # A legacy rounded PNG is treated as an icon on a second plate by some
    # launchers. Use an adaptive icon with the original ice art as its face.
    # The system shows the central 72 of 108 units. An inset of 14% leaves
    # slight bleed at the edge while retaining the gold mark and frosted rim.
    $adaptive = Join-Path $res 'mipmap-anydpi-v26'
    $drawable = Join-Path $res 'drawable'
    $values = Join-Path $res 'values'
    $nightValues = Join-Path $res 'values-night'
    New-Item -ItemType Directory -Path $adaptive, $drawable, $values, $nightValues -Force | Out-Null
    Set-Content -LiteralPath (Join-Path $adaptive 'tris_academy_winter_tile.xml') -Encoding UTF8 -Value @'
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@color/tris_academy_winter_tile_background"/>
    <foreground android:drawable="@drawable/tris_academy_winter_face"/>
</adaptive-icon>
'@
    Set-Content -LiteralPath (Join-Path $drawable 'tris_academy_winter_face.xml') -Encoding UTF8 -Value @'
<inset xmlns:android="http://schemas.android.com/apk/res/android"
    android:drawable="@mipmap/tris_academy_winter_launcher"
    android:inset="14%"/>
'@
    Set-Content -LiteralPath (Join-Path $values 'tris_academy_winter_tile.xml') -Encoding UTF8 -Value @'
<resources>
    <item type="mipmap" name="tris_academy_winter_tile">@mipmap/tris_academy_winter_launcher</item>
    <color name="tris_academy_winter_tile_background">#D3DFE7</color>
</resources>
'@
    Set-Content -LiteralPath (Join-Path $nightValues 'tris_academy_winter_tile.xml') -Encoding UTF8 -Value @'
<resources>
    <color name="tris_academy_winter_tile_background">#34383D</color>
</resources>
'@
    $launcherIcon = '@mipmap/tris_academy_winter_tile'
}
# Use new resource names so cached or local mipmap PNGs cannot win.
[xml]$xml = Get-Content $manifest -Raw
$ns = 'http://schemas.android.com/apk/res/android'
$application = $xml.SelectSingleNode('/manifest/application')
if (!$application) { throw 'Android application manifest node not found.' }
$application.SetAttribute('icon', $ns, $launcherIcon)
$application.SetAttribute('roundIcon', $ns, $launcherIcon)
$xml.Save($manifest)
# Capacitor's launch theme must use the transparent mark, not the old splash
# bitmap or an icon-background plate. Android still requires a window color.
$manager = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
$manager.AddNamespace('android', $ns)
$launcher = $xml.SelectSingleNode('/manifest/application/activity[intent-filter/action[@android:name="android.intent.action.MAIN"]]', $manager)
$theme = if ($launcher) { $launcher.GetAttribute('theme', $ns) } else { '' }
if ($theme -notlike '@style/*') { $theme = '@style/AppTheme.NoActionBarLaunch' }
$styleName = $theme.Substring(7)
$updated = 0
Get-ChildItem $res -Directory | Where-Object { $_.Name -like 'values*' } | ForEach-Object {
    Get-ChildItem $_.FullName -Filter '*.xml' -File | ForEach-Object {
        [xml]$styles = Get-Content $_.FullName -Raw
        $style = $styles.SelectSingleNode("/resources/style[@name='$styleName']")
        if ($style) {
            $items = @{
                windowSplashScreenAnimatedIcon = '@drawable/tris_academy_mark'
                windowSplashScreenBackground = '#FAFAFA'
                'android:windowSplashScreenAnimatedIcon' = '@drawable/tris_academy_mark'
                'android:windowSplashScreenIconBackgroundColor' = '@android:color/transparent'
                'android:windowSplashScreenBackground' = '#FAFAFA'
            }
            foreach ($key in $items.Keys) {
                $item = $style.SelectSingleNode("item[@name='$key']")
                if (!$item) {
                    $item = $styles.CreateElement('item')
                    $item.SetAttribute('name', $key)
                    [void]$style.AppendChild($item)
                }
                $item.InnerText = $items[$key]
            }
            $styles.Save($_.FullName)
            $updated++
        }
    }
}
if (!$updated) { Write-Warning "Launch theme $styleName not found; splash appearance unchanged." }
Write-Host "TRIS Academy: launcher $launcherIcon installed; vector splash retained."
