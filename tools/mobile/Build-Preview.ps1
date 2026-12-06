# Builds a separate release-signed Android pilot; does not modify DEV or deploy the server.
param(
    [string]$Keystore = (Join-Path $env:USERPROFILE '.tris-signing\tris-academy.jks'),
    [switch]$PlayBundle,
    [ValidateRange(0, 2100000000)][int]$VersionCode = 0
)
$ErrorActionPreference = 'Stop'
if ($PlayBundle -and $VersionCode -lt 1) { throw 'Specify an unused Play Console -VersionCode (higher than all previous releases).' }
if (!$PlayBundle -and $VersionCode -ne 0) { throw '-VersionCode is supported with -PlayBundle only.' }
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
function Run([scriptblock]$Command) {
    & $Command
    if ($LASTEXITCODE -ne 0) { throw "Command failed (exit $LASTEXITCODE): $Command" }
}
$Keystore = (Resolve-Path $Keystore).Path
$env:ANDROID_HOME = Join-Path $env:LOCALAPPDATA 'Android\Sdk'
$jdk = Get-ChildItem 'C:\Program Files\Eclipse Adoptium' -Directory -Filter 'jdk-21*' -ErrorAction SilentlyContinue | Select-Object -First 1
if (!$jdk) { throw 'Temurin JDK 21 not found.' }
$env:JAVA_HOME = $jdk.FullName
$env:Path = "$env:JAVA_HOME\bin;$env:ANDROID_HOME\platform-tools;$env:Path"
$tools = Get-ChildItem (Join-Path $env:ANDROID_HOME 'build-tools') -Directory | Where-Object { (Test-Path (Join-Path $_.FullName 'apksigner.bat')) -and (Test-Path (Join-Path $_.FullName 'zipalign.exe')) } | Sort-Object Name -Descending | Select-Object -First 1
if (!$tools) { throw 'Android build-tools with apksigner and zipalign are required.' }
$expected = '8fe00f9b1dc44d2b29d75bce03df01cc4fd97143869298bd9b92bac38c66a00b'
$build = Join-Path $env:LOCALAPPDATA ('TRIS\preview-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
if (Test-Path $build) { throw 'Build directory already exists.' }
$utf8 = New-Object System.Text.UTF8Encoding($false)
$source = Join-Path $PSScriptRoot 'preview\android'
$version = @{}
foreach ($name in @('core','cli','android')) {
    $package = Join-Path $root "mobile\node_modules\@capacitor\$name\package.json"
    if (!(Test-Path $package)) { throw "Install the existing DEV mobile npm dependencies first: $name" }
    $version[$name] = (Get-Content $package -Raw | ConvertFrom-Json).version
}
New-Item -ItemType Directory -Path (Join-Path $build 'www') -Force | Out-Null
Push-Location $build
try {
    Run { npm.cmd init -y }
    Run { npm.cmd install --save-exact "@capacitor/core@$($version.core)" "@capacitor/cli@$($version.cli)" "@capacitor/android@$($version.android)" }
    $config = @{
        appId = 'eu.trisservice.academy'
        appName = 'TRIS Academy'
        webDir = 'www'
        server = @{ url = 'https://academy.trisservice.eu/mobile-preview/login'; cleartext = $false }
    }
    [IO.File]::WriteAllText((Join-Path $build 'capacitor.config.json'), ($config | ConvertTo-Json -Depth 10), $utf8)
    [IO.File]::WriteAllText((Join-Path $build 'www\index.html'), '<!doctype html><meta charset="utf-8"><title>TRIS Academy</title><p>Connection required.</p>', $utf8)
    # App Links use the Capacitor App plugin matching the installed major.
    $appPackage = Join-Path $root 'mobile\node_modules\@capacitor\app\package.json'
    $appMajor = ($version.core -split '\.')[0]
    $appVersion = if (Test-Path $appPackage) { (Get-Content $appPackage -Raw | ConvertFrom-Json).version } else { $appMajor }
    if (($appVersion -split '\.')[0] -ne $appMajor) { throw 'Capacitor App major must match Core.' }
    Run { npm.cmd install --save-exact "@capacitor/app@$appVersion" }
    # Pin the tested DEV Haptics version; do not silently produce a release without it.
    $hapticsPackage = Join-Path $root 'mobile\node_modules\@capacitor\haptics\package.json'
    if (!(Test-Path $hapticsPackage)) { throw 'Install and test DEV Haptics first.' }
    $hapticsVersion = (Get-Content $hapticsPackage -Raw | ConvertFrom-Json).version
    if (($hapticsVersion -split '\.')[0] -ne $appMajor) { throw 'Capacitor Haptics major must match Core.' }
    Run { npm.cmd install --save-exact "@capacitor/haptics@$hapticsVersion" }

    Run { npx.cmd cap add android }
    $android = Join-Path $build 'android'
    if ($PlayBundle) {
        $gradleFile = Join-Path $android 'app\build.gradle'
        $gradleText = [IO.File]::ReadAllText($gradleFile)
        $versionPattern = [regex]'(?m)^([ \t]*versionCode[ \t]+)\d+([ \t]*\r?)    $java = Join-Path $android 'app\src\main\java\eu\trisservice\academy'
    Copy-Item (Join-Path $source '*.java') -Destination $java -Force
    $manifest = Join-Path $android 'app\src\main\AndroidManifest.xml'
    $xml = New-Object System.Xml.XmlDocument
    $xml.Load($manifest)
    $ns = 'http://schemas.android.com/apk/res/android'
    $manager = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
    $manager.AddNamespace('android', $ns)
    $application = $xml.SelectSingleNode('/manifest/application', $manager)
    $activity = $application.SelectSingleNode('activity[@android:name=".MainActivity" or @android:name="eu.trisservice.academy.MainActivity"]', $manager)
    if (!$activity -or $activity.GetAttribute('launchMode', $ns) -ne 'singleTask') { throw 'Unexpected generated activity.' }
    $application.SetAttribute('usesCleartextTraffic', $ns, 'false') | Out-Null
    $fragment = $xml.CreateDocumentFragment()
    $fragment.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="app188385556-login.tg.dev" android:path="/tglogin" />
</intent-filter>
'@
    [void]$activity.AppendChild($fragment)
    # Keep the Telegram OAuth callback separate from ordinary Academy links.
    $academyLinks = $xml.CreateDocumentFragment()
    $academyLinks.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="academy.trisservice.eu" />
    <data android:path="/home" />
    <data android:pathPrefix="/home/" />
    <data android:path="/menu" />
    <data android:pathPrefix="/menu/" />
    <data android:path="/shift-plan" />
    <data android:pathPrefix="/shift-plan/" />
    <data android:path="/analytics" />
    <data android:pathPrefix="/analytics/" />
    <data android:path="/knowledge" />
    <data android:pathPrefix="/knowledge/" />
    <data android:path="/checks" />
    <data android:pathPrefix="/checks/" />
    <data android:path="/coachings" />
    <data android:pathPrefix="/coachings/" />
    <data android:path="/applications" />
    <data android:pathPrefix="/applications/" />
    <data android:path="/profile" />
    <data android:pathPrefix="/profile/" />
    <data android:path="/quality-department" />
    <data android:pathPrefix="/quality-department/" />
    <data android:path="/users" />
    <data android:pathPrefix="/users/" />
    <data android:path="/apartments" />
    <data android:pathPrefix="/apartments/" />
    <data android:path="/antigoccia" />
    <data android:pathPrefix="/antigoccia/" />
    <data android:path="/tasks" />
    <data android:pathPrefix="/tasks/" />
</intent-filter>
'@
    [void]$activity.AppendChild($academyLinks)
    $xml.Save($manifest)
    $devRes = Join-Path $root 'mobile\android\app\src\main\res'
    $releaseRes = Join-Path $android 'app\src\main\res'
    if (Test-Path $devRes) {
        Get-ChildItem $devRes -Directory | Where-Object { $_.Name -like 'mipmap*' } | ForEach-Object {
            Copy-Item $_.FullName -Destination $releaseRes -Recurse -Force
        }
    }
    & (Join-Path $PSScriptRoot 'media-picker\Install-DevMediaPicker.ps1') -AndroidRoot $android -ReleasePreview
    Run { npx.cmd cap sync android }
    Set-Location $android
    Run { .\gradlew.bat assembleRelease }
    $unsigned = Join-Path $android 'app\build\outputs\apk\release\app-release-unsigned.apk'
    if (!(Test-Path $unsigned)) { throw 'Expected unsigned release APK is missing.' }
    $aligned = Join-Path $build 'aligned.apk'
    $signed = Join-Path $build 'TRIS-Academy-1.0-preview.apk'
    $zipalign = Join-Path $tools.FullName 'zipalign.exe'
    $apksigner = Join-Path $tools.FullName 'apksigner.bat'
    Run { & $zipalign -f -p 4 $unsigned $aligned }
    Write-Host 'Enter keystore password locally when prompted.'
    Run { & $apksigner sign --ks $Keystore --ks-key-alias tris-academy --out $signed $aligned }
    $verification = & $apksigner verify --verbose --print-certs $signed
    if ($LASTEXITCODE -ne 0 -or ($verification -join "`n") -notmatch "(?i)certificate SHA-256 digest:\s*$expected") {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw 'Release APK signature does not match registered BotFather fingerprint.'
    }
    $verification | Write-Host
    # Inspect the signed artifact rather than trusting only the input project.
    try {
        $aapt = Join-Path $tools.FullName 'aapt.exe'
        if (!(Test-Path $aapt)) { throw 'Android aapt is required for release verification.' }
        $badging = & $aapt dump badging $signed
        if ($LASTEXITCODE -ne 0) { throw 'Unable to inspect signed APK manifest.' }
        $packageLine = $badging | Where-Object { $_ -match '^package:' }
        if ($packageLine -notmatch "^package: name='eu\.trisservice\.academy' " -or ($badging | Where-Object { $_ -match '^application-debuggable' })) {
            throw 'Unexpected package or debuggable release APK.'
        }
        if ($PlayBundle) {
            $target = $badging | Where-Object { $_ -match "^targetSdkVersion:'\d+'$" } | Select-Object -First 1
            if (!$target -or $target -notmatch "^targetSdkVersion:'(\d+)'$" -or [int]$Matches[1] -lt 36) {
                throw 'Google Play submission requires target API 36 or newer; update the Android SDK/Capacitor configuration.'
            }
            if ($packageLine -notmatch "versionCode='$VersionCode'") { throw 'Unexpected Play versionCode in release APK.' }
        }
        Add-Type -AssemblyName System.IO.Compression.FileSystem
        $archive = [IO.Compression.ZipFile]::OpenRead($signed)
        try {
            $readAsset = {
                param([string]$Name)
                $entry = $archive.GetEntry($Name)
                if (!$entry) { throw "Required APK asset missing: $Name" }
                $reader = [IO.StreamReader]::new($entry.Open())
                try { $reader.ReadToEnd() } finally { $reader.Dispose() }
            }
            $configText = & $readAsset 'assets/capacitor.config.json'
            $packagedConfig = $configText | ConvertFrom-Json
            if ($packagedConfig.appId -ne 'eu.trisservice.academy' -or
                $packagedConfig.server.url -ne 'https://academy.trisservice.eu/mobile-preview/login' -or
                $packagedConfig.server.cleartext -ne $false) { throw 'Release APK contains an unexpected Capacitor endpoint.' }
            $pluginText = & $readAsset 'assets/capacitor.plugins.json'
            $plugins = $pluginText | ConvertFrom-Json
            $classes = @($plugins | ForEach-Object { $_.classpath })
            if ($classes -notcontains 'com.capacitorjs.plugins.haptics.HapticsPlugin' -or $classes -notcontains 'com.capacitorjs.plugins.app.AppPlugin') { throw 'Required native plugins are missing from the release.' }
            if ($classes -match 'PushNotificationsPlugin|TrisWidgetPlugin|\.dev\.') { throw 'Unexpected DEV-only plugin in signed pilot.' }
        } finally { $archive.Dispose() }
    } catch {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw
    }
    $packageLine | Write-Host
    $hash = (Get-FileHash $signed -Algorithm SHA256).Hash
    Write-Host "APK SHA-256: $hash"
    Write-Host 'Pilot native features: Telegram login, Haptics, media picker. Widgets and push are not enabled in this build.'
    Write-Host "Signed APK: $signed"
    Write-Host 'Do not distribute until server preflight, approved-account login and App Link checks pass.'
    if ($PlayBundle) {
        # AAB is for the allowlisted pilot in Play internal testing, not public rollout.
        # The Play app-signing certificate must also be authorized for Telegram/App Links.
        Run { .\gradlew.bat bundleRelease }
        $unsignedBundle = Join-Path $android 'app\build\outputs\bundle\release\app-release.aab'
        if (!(Test-Path $unsignedBundle)) { throw 'Expected release app bundle is missing.' }
        $signedBundle = Join-Path $build "TRIS-Academy-1.0-$VersionCode-internal.aab"
        $jarsigner = Join-Path $env:JAVA_HOME 'bin\jarsigner.exe'
        $keytool = Join-Path $env:JAVA_HOME 'bin\keytool.exe'
        try {
            Write-Host 'Enter the keystore password locally when prompted for AAB signing.'
            Run { & $jarsigner -keystore $Keystore -signedjar $signedBundle $unsignedBundle tris-academy }
            $bundleVerification = & $jarsigner '-J-Duser.language=en' '-J-Duser.country=US' -verify $signedBundle
            if ($LASTEXITCODE -ne 0 -or ($bundleVerification -join "`n") -notmatch 'jar verified\.') { throw 'AAB signature verification failed.' }
            $bundleCertificate = & $keytool '-J-Duser.language=en' '-J-Duser.country=US' -printcert -jarfile $signedBundle
            $certExit = $LASTEXITCODE
            $fingerprints = @($bundleCertificate | ForEach-Object {
                if ($_ -match '^\s*SHA256:\s*([0-9A-Fa-f:]+)\s*
} finally { Pop-Location }

        if ($versionPattern.Matches($gradleText).Count -ne 1) { throw 'Unexpected Android versionCode configuration.' }
        $gradleText = $versionPattern.Replace($gradleText, ('${1}' + [string]$VersionCode + '${2}'), 1)
        [IO.File]::WriteAllText($gradleFile, $gradleText, $utf8)
    }
    $java = Join-Path $android 'app\src\main\java\eu\trisservice\academy'
    Copy-Item (Join-Path $source '*.java') -Destination $java -Force
    $manifest = Join-Path $android 'app\src\main\AndroidManifest.xml'
    $xml = New-Object System.Xml.XmlDocument
    $xml.Load($manifest)
    $ns = 'http://schemas.android.com/apk/res/android'
    $manager = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
    $manager.AddNamespace('android', $ns)
    $application = $xml.SelectSingleNode('/manifest/application', $manager)
    $activity = $application.SelectSingleNode('activity[@android:name=".MainActivity" or @android:name="eu.trisservice.academy.MainActivity"]', $manager)
    if (!$activity -or $activity.GetAttribute('launchMode', $ns) -ne 'singleTask') { throw 'Unexpected generated activity.' }
    $application.SetAttribute('usesCleartextTraffic', $ns, 'false') | Out-Null
    $fragment = $xml.CreateDocumentFragment()
    $fragment.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="app188385556-login.tg.dev" android:path="/tglogin" />
</intent-filter>
'@
    [void]$activity.AppendChild($fragment)
    # Keep the Telegram OAuth callback separate from ordinary Academy links.
    $academyLinks = $xml.CreateDocumentFragment()
    $academyLinks.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="academy.trisservice.eu" />
    <data android:path="/home" />
    <data android:pathPrefix="/home/" />
    <data android:path="/menu" />
    <data android:pathPrefix="/menu/" />
    <data android:path="/shift-plan" />
    <data android:pathPrefix="/shift-plan/" />
    <data android:path="/analytics" />
    <data android:pathPrefix="/analytics/" />
    <data android:path="/knowledge" />
    <data android:pathPrefix="/knowledge/" />
    <data android:path="/checks" />
    <data android:pathPrefix="/checks/" />
    <data android:path="/coachings" />
    <data android:pathPrefix="/coachings/" />
    <data android:path="/applications" />
    <data android:pathPrefix="/applications/" />
    <data android:path="/profile" />
    <data android:pathPrefix="/profile/" />
    <data android:path="/quality-department" />
    <data android:pathPrefix="/quality-department/" />
    <data android:path="/users" />
    <data android:pathPrefix="/users/" />
    <data android:path="/apartments" />
    <data android:pathPrefix="/apartments/" />
    <data android:path="/antigoccia" />
    <data android:pathPrefix="/antigoccia/" />
    <data android:path="/tasks" />
    <data android:pathPrefix="/tasks/" />
</intent-filter>
'@
    [void]$activity.AppendChild($academyLinks)
    $xml.Save($manifest)
    $devRes = Join-Path $root 'mobile\android\app\src\main\res'
    $releaseRes = Join-Path $android 'app\src\main\res'
    if (Test-Path $devRes) {
        Get-ChildItem $devRes -Directory | Where-Object { $_.Name -like 'mipmap*' } | ForEach-Object {
            Copy-Item $_.FullName -Destination $releaseRes -Recurse -Force
        }
    }
    & (Join-Path $PSScriptRoot 'media-picker\Install-DevMediaPicker.ps1') -AndroidRoot $android -ReleasePreview
    Run { npx.cmd cap sync android }
    Set-Location $android
    Run { .\gradlew.bat assembleRelease }
    $unsigned = Join-Path $android 'app\build\outputs\apk\release\app-release-unsigned.apk'
    if (!(Test-Path $unsigned)) { throw 'Expected unsigned release APK is missing.' }
    $aligned = Join-Path $build 'aligned.apk'
    $signed = Join-Path $build 'TRIS-Academy-1.0-preview.apk'
    $zipalign = Join-Path $tools.FullName 'zipalign.exe'
    $apksigner = Join-Path $tools.FullName 'apksigner.bat'
    Run { & $zipalign -f -p 4 $unsigned $aligned }
    Write-Host 'Enter keystore password locally when prompted.'
    Run { & $apksigner sign --ks $Keystore --ks-key-alias tris-academy --out $signed $aligned }
    $verification = & $apksigner verify --verbose --print-certs $signed
    if ($LASTEXITCODE -ne 0 -or ($verification -join "`n") -notmatch "(?i)certificate SHA-256 digest:\s*$expected") {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw 'Release APK signature does not match registered BotFather fingerprint.'
    }
    $verification | Write-Host
    # Inspect the signed artifact rather than trusting only the input project.
    try {
        $aapt = Join-Path $tools.FullName 'aapt.exe'
        if (!(Test-Path $aapt)) { throw 'Android aapt is required for release verification.' }
        $badging = & $aapt dump badging $signed
        if ($LASTEXITCODE -ne 0) { throw 'Unable to inspect signed APK manifest.' }
        $packageLine = $badging | Where-Object { $_ -match '^package:' }
        if ($packageLine -notmatch "^package: name='eu\.trisservice\.academy' " -or ($badging | Where-Object { $_ -match '^application-debuggable' })) {
            throw 'Unexpected package or debuggable release APK.'
        }
        Add-Type -AssemblyName System.IO.Compression.FileSystem
        $archive = [IO.Compression.ZipFile]::OpenRead($signed)
        try {
            $readAsset = {
                param([string]$Name)
                $entry = $archive.GetEntry($Name)
                if (!$entry) { throw "Required APK asset missing: $Name" }
                $reader = [IO.StreamReader]::new($entry.Open())
                try { $reader.ReadToEnd() } finally { $reader.Dispose() }
            }
            $packagedConfig = (& $readAsset 'assets/capacitor.config.json') | ConvertFrom-Json
            if ($packagedConfig.appId -ne 'eu.trisservice.academy' -or
                $packagedConfig.server.url -ne 'https://academy.trisservice.eu/mobile-preview/login' -or
                $packagedConfig.server.cleartext -ne $false) { throw 'Release APK contains an unexpected Capacitor endpoint.' }
            $plugins = (& $readAsset 'assets/capacitor.plugins.json') | ConvertFrom-Json
            $classes = @($plugins | ForEach-Object { $_.classpath })
            if ($classes -notcontains 'com.capacitorjs.plugins.haptics.HapticsPlugin' -or $classes -notcontains 'com.capacitorjs.plugins.app.AppPlugin') { throw 'Required native plugins are missing from the release.' }
            if ($classes -match 'PushNotificationsPlugin|TrisWidgetPlugin|\.dev\.') { throw 'Unexpected DEV-only plugin in signed pilot.' }
        } finally { $archive.Dispose() }
    } catch {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw
    }
    $packageLine | Write-Host
    $hash = (Get-FileHash $signed -Algorithm SHA256).Hash
    Write-Host "APK SHA-256: $hash"
    Write-Host 'Pilot native features: Telegram login, Haptics, media picker. Widgets and push are not enabled in this build.'
    Write-Host "Signed APK: $signed"
    Write-Host 'Do not distribute until server preflight, approved-account login and App Link checks pass.'
} finally { Pop-Location }
) { ($Matches[1] -replace ':', '').ToLowerInvariant() }
            })
            if ($certExit -ne 0 -or $fingerprints -notcontains $expected) { throw 'AAB signer does not match the existing pilot certificate.' }
            $bundleArchive = [IO.Compression.ZipFile]::OpenRead($signedBundle)
            try {
                foreach ($asset in @(@{Name='capacitor.config.json';Text=$configText}, @{Name='capacitor.plugins.json';Text=$pluginText})) {
                    $entry = $bundleArchive.GetEntry('base/assets/' + $asset.Name)
                    if (!$entry) { throw "Required AAB asset missing: $($asset.Name)" }
                    $reader = [IO.StreamReader]::new($entry.Open())
                    try {
                        if ($reader.ReadToEnd() -cne $asset.Text) { throw "AAB asset differs from the verified APK: $($asset.Name)" }
                    } finally { $reader.Dispose() }
                }
                if (!$bundleArchive.GetEntry('base/manifest/AndroidManifest.xml')) { throw 'AAB manifest is missing.' }
            } finally { $bundleArchive.Dispose() }
        } catch {
            Remove-Item $signedBundle -Force -ErrorAction SilentlyContinue
            throw
        }
        Write-Host "AAB SHA-256: $((Get-FileHash $signedBundle -Algorithm SHA256).Hash)"
        Write-Host "Signed AAB: $signedBundle"
        Write-Host 'INTERNAL TESTING ONLY: verify Play App Signing certificate, backend pilot access, Telegram login, and App Links before distribution.'
    }
} finally { Pop-Location }

        if ($versionPattern.Matches($gradleText).Count -ne 1) { throw 'Unexpected Android versionCode configuration.' }
        $gradleText = $versionPattern.Replace($gradleText, ('${1}' + [string]$VersionCode + '${2}'), 1)
        [IO.File]::WriteAllText($gradleFile, $gradleText, $utf8)
    }
    $java = Join-Path $android 'app\src\main\java\eu\trisservice\academy'
    Copy-Item (Join-Path $source '*.java') -Destination $java -Force
    $manifest = Join-Path $android 'app\src\main\AndroidManifest.xml'
    $xml = New-Object System.Xml.XmlDocument
    $xml.Load($manifest)
    $ns = 'http://schemas.android.com/apk/res/android'
    $manager = New-Object System.Xml.XmlNamespaceManager($xml.NameTable)
    $manager.AddNamespace('android', $ns)
    $application = $xml.SelectSingleNode('/manifest/application', $manager)
    $activity = $application.SelectSingleNode('activity[@android:name=".MainActivity" or @android:name="eu.trisservice.academy.MainActivity"]', $manager)
    if (!$activity -or $activity.GetAttribute('launchMode', $ns) -ne 'singleTask') { throw 'Unexpected generated activity.' }
    $application.SetAttribute('usesCleartextTraffic', $ns, 'false') | Out-Null
    $fragment = $xml.CreateDocumentFragment()
    $fragment.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="app188385556-login.tg.dev" android:path="/tglogin" />
</intent-filter>
'@
    [void]$activity.AppendChild($fragment)
    # Keep the Telegram OAuth callback separate from ordinary Academy links.
    $academyLinks = $xml.CreateDocumentFragment()
    $academyLinks.InnerXml = @'
<intent-filter xmlns:android="http://schemas.android.com/apk/res/android" android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="academy.trisservice.eu" />
    <data android:path="/home" />
    <data android:pathPrefix="/home/" />
    <data android:path="/menu" />
    <data android:pathPrefix="/menu/" />
    <data android:path="/shift-plan" />
    <data android:pathPrefix="/shift-plan/" />
    <data android:path="/analytics" />
    <data android:pathPrefix="/analytics/" />
    <data android:path="/knowledge" />
    <data android:pathPrefix="/knowledge/" />
    <data android:path="/checks" />
    <data android:pathPrefix="/checks/" />
    <data android:path="/coachings" />
    <data android:pathPrefix="/coachings/" />
    <data android:path="/applications" />
    <data android:pathPrefix="/applications/" />
    <data android:path="/profile" />
    <data android:pathPrefix="/profile/" />
    <data android:path="/quality-department" />
    <data android:pathPrefix="/quality-department/" />
    <data android:path="/users" />
    <data android:pathPrefix="/users/" />
    <data android:path="/apartments" />
    <data android:pathPrefix="/apartments/" />
    <data android:path="/antigoccia" />
    <data android:pathPrefix="/antigoccia/" />
    <data android:path="/tasks" />
    <data android:pathPrefix="/tasks/" />
</intent-filter>
'@
    [void]$activity.AppendChild($academyLinks)
    $xml.Save($manifest)
    $devRes = Join-Path $root 'mobile\android\app\src\main\res'
    $releaseRes = Join-Path $android 'app\src\main\res'
    if (Test-Path $devRes) {
        Get-ChildItem $devRes -Directory | Where-Object { $_.Name -like 'mipmap*' } | ForEach-Object {
            Copy-Item $_.FullName -Destination $releaseRes -Recurse -Force
        }
    }
    & (Join-Path $PSScriptRoot 'media-picker\Install-DevMediaPicker.ps1') -AndroidRoot $android -ReleasePreview
    Run { npx.cmd cap sync android }
    Set-Location $android
    Run { .\gradlew.bat assembleRelease }
    $unsigned = Join-Path $android 'app\build\outputs\apk\release\app-release-unsigned.apk'
    if (!(Test-Path $unsigned)) { throw 'Expected unsigned release APK is missing.' }
    $aligned = Join-Path $build 'aligned.apk'
    $signed = Join-Path $build 'TRIS-Academy-1.0-preview.apk'
    $zipalign = Join-Path $tools.FullName 'zipalign.exe'
    $apksigner = Join-Path $tools.FullName 'apksigner.bat'
    Run { & $zipalign -f -p 4 $unsigned $aligned }
    Write-Host 'Enter keystore password locally when prompted.'
    Run { & $apksigner sign --ks $Keystore --ks-key-alias tris-academy --out $signed $aligned }
    $verification = & $apksigner verify --verbose --print-certs $signed
    if ($LASTEXITCODE -ne 0 -or ($verification -join "`n") -notmatch "(?i)certificate SHA-256 digest:\s*$expected") {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw 'Release APK signature does not match registered BotFather fingerprint.'
    }
    $verification | Write-Host
    # Inspect the signed artifact rather than trusting only the input project.
    try {
        $aapt = Join-Path $tools.FullName 'aapt.exe'
        if (!(Test-Path $aapt)) { throw 'Android aapt is required for release verification.' }
        $badging = & $aapt dump badging $signed
        if ($LASTEXITCODE -ne 0) { throw 'Unable to inspect signed APK manifest.' }
        $packageLine = $badging | Where-Object { $_ -match '^package:' }
        if ($packageLine -notmatch "^package: name='eu\.trisservice\.academy' " -or ($badging | Where-Object { $_ -match '^application-debuggable' })) {
            throw 'Unexpected package or debuggable release APK.'
        }
        Add-Type -AssemblyName System.IO.Compression.FileSystem
        $archive = [IO.Compression.ZipFile]::OpenRead($signed)
        try {
            $readAsset = {
                param([string]$Name)
                $entry = $archive.GetEntry($Name)
                if (!$entry) { throw "Required APK asset missing: $Name" }
                $reader = [IO.StreamReader]::new($entry.Open())
                try { $reader.ReadToEnd() } finally { $reader.Dispose() }
            }
            $packagedConfig = (& $readAsset 'assets/capacitor.config.json') | ConvertFrom-Json
            if ($packagedConfig.appId -ne 'eu.trisservice.academy' -or
                $packagedConfig.server.url -ne 'https://academy.trisservice.eu/mobile-preview/login' -or
                $packagedConfig.server.cleartext -ne $false) { throw 'Release APK contains an unexpected Capacitor endpoint.' }
            $plugins = (& $readAsset 'assets/capacitor.plugins.json') | ConvertFrom-Json
            $classes = @($plugins | ForEach-Object { $_.classpath })
            if ($classes -notcontains 'com.capacitorjs.plugins.haptics.HapticsPlugin' -or $classes -notcontains 'com.capacitorjs.plugins.app.AppPlugin') { throw 'Required native plugins are missing from the release.' }
            if ($classes -match 'PushNotificationsPlugin|TrisWidgetPlugin|\.dev\.') { throw 'Unexpected DEV-only plugin in signed pilot.' }
        } finally { $archive.Dispose() }
    } catch {
        Remove-Item $signed -Force -ErrorAction SilentlyContinue
        throw
    }
    $packageLine | Write-Host
    $hash = (Get-FileHash $signed -Algorithm SHA256).Hash
    Write-Host "APK SHA-256: $hash"
    Write-Host 'Pilot native features: Telegram login, Haptics, media picker. Widgets and push are not enabled in this build.'
    Write-Host "Signed APK: $signed"
    Write-Host 'Do not distribute until server preflight, approved-account login and App Link checks pass.'
} finally { Pop-Location }
