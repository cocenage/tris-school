# Optional DEV-only gallery picker. Does not modify release/preview builds.
param([Parameter(Mandatory=$true)][string]$AndroidRoot)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$java = Join-Path $root 'app\src\main\java\eu\trisservice\academy\dev'
$main = Join-Path $java 'MainActivity.java'
$manifest = Join-Path $root 'app\src\main\AndroidManifest.xml'
$gradle = Join-Path $root 'app\build.gradle'
foreach ($file in @($main,$manifest,$gradle)) {
    if (!(Test-Path $file)) { throw "Missing DEV file: $file" }
}
if ([IO.File]::ReadAllText($gradle) -notmatch 'applicationId\s+["'']eu\.trisservice\.academy\.dev["'']') {
    throw 'Refusing to modify a non-DEV package.'
}
$old = [IO.File]::ReadAllText($main)
$anchor = 'super.onCreate(savedInstanceState);'
if ([regex]::Matches($old, [regex]::Escape($anchor)).Count -ne 1) { throw 'Unexpected MainActivity onCreate.' }
$register = 'registerPlugin(TrisMediaPickerPlugin.class);'
$install = 'getBridge().getWebView().setWebChromeClient(new TrisMediaChromeClient(getBridge()));'
if (!$old.Contains($register)) { $old = $old.Replace($anchor, $register + [Environment]::NewLine + '        ' + $anchor) }
if (!$old.Contains($install)) { $old = $old.Replace($anchor, $anchor + [Environment]::NewLine + '        ' + $install) }
$xml = New-Object System.Xml.XmlDocument
$xml.PreserveWhitespace = $true
$xml.Load($manifest)
$ns = 'http://schemas.android.com/apk/res/android'
$manager = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
$manager.AddNamespace('android',$ns)
$permissions = @(
    @{ name = 'android.permission.CAMERA' },
    @{ name = 'android.permission.READ_EXTERNAL_STORAGE'; max = '32' },
    @{ name = 'android.permission.READ_MEDIA_IMAGES' },
    @{ name = 'android.permission.READ_MEDIA_VIDEO' },
    @{ name = 'android.permission.READ_MEDIA_VISUAL_USER_SELECTED' }
)
foreach ($p in $permissions) {
    $node = $xml.SelectSingleNode('/manifest/uses-permission[@android:name="' + $p.name + '"]', $manager)
    if (!$node) {
        $node = $xml.CreateElement('uses-permission')
        $node.SetAttribute('name', $ns, $p.name) | Out-Null
        [void]$xml.DocumentElement.AppendChild($node)
    }
    if ($p.max) { $node.SetAttribute('maxSdkVersion', $ns, $p.max) | Out-Null }
}
$utf8 = New-Object System.Text.UTF8Encoding($false)
Copy-Item (Join-Path $PSScriptRoot 'android\*.java') -Destination $java -Force
[IO.File]::WriteAllText($main,$old,$utf8)
$xml.Save($manifest)
Write-Host 'TRIS DEV native media picker configured.'
