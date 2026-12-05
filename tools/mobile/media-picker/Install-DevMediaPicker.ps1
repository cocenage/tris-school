# Install the shared picker into an explicitly selected generated Android flavor.
param([Parameter(Mandatory=$true)][string]$AndroidRoot, [switch]$ReleasePreview)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path $AndroidRoot).Path
$package = if ($ReleasePreview) { 'eu.trisservice.academy' } else { 'eu.trisservice.academy.dev' }
$java = Join-Path $root ('app\src\main\java\' + $package.Replace('.', '\'))
$main = Join-Path $java 'MainActivity.java'
$manifest = Join-Path $root 'app\src\main\AndroidManifest.xml'
$gradle = Join-Path $root 'app\build.gradle'
foreach ($file in @($main,$manifest,$gradle)) {
    if (!(Test-Path $file)) { throw "Missing DEV file: $file" }
}
if ([IO.File]::ReadAllText($gradle) -notmatch ('applicationId\s+["'']' + [regex]::Escape($package) + '["'']')) {
    throw 'Generated package does not match the explicitly requested flavor.'
}
$old = [IO.File]::ReadAllText($main)
$anchor = if ($ReleasePreview) { 'super.onCreate(state);' } else { 'super.onCreate(savedInstanceState);' }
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
Get-ChildItem (Join-Path $PSScriptRoot 'android') -Filter '*.java' -File | ForEach-Object {
    $source = [IO.File]::ReadAllText($_.FullName)
    if ($ReleasePreview) {
        $source = $source.Replace('package eu.trisservice.academy.dev;', 'package eu.trisservice.academy;')
        # A release picker may access the library only from the production HTTPS origin.
        $source = $source.Replace('("http".equals(page.getScheme()) && "127.0.0.1".equals(page.getHost()) && page.getPort() == 8765)', 'false')
        if ($source.Contains('eu.trisservice.academy.dev') -or $source.Contains('127.0.0.1')) { throw 'Unexpected DEV reference in release picker.' }
    }
    [IO.File]::WriteAllText((Join-Path $java $_.Name), $source, $utf8)
}
[IO.File]::WriteAllText($main,$old,$utf8)
$xml.Save($manifest)
Write-Host "TRIS native media picker configured for $package."
