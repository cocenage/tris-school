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
Write-Host 'TRIS Academy: vector mark and independent adaptive background installed.'

# Install the glass adaptive icon after the standard brand resources.
$glassRes = Join-Path $PSScriptRoot 'glass\res'
Get-ChildItem $glassRes -Directory | ForEach-Object {
    $destination = Join-Path $res $_.Name
    New-Item -ItemType Directory -Force $destination | Out-Null
    Get-ChildItem $_.FullName -File | Copy-Item -Destination $destination -Force
}
[xml]$glassManifest = Get-Content $manifest -Raw
$glassApplication = $glassManifest.SelectSingleNode('/manifest/application')
$glassApplication.SetAttribute('icon', $ns, '@mipmap/tris_glass_icon')
$glassApplication.SetAttribute('roundIcon', $ns, '@mipmap/tris_glass_icon')
$glassManifest.Save($manifest)