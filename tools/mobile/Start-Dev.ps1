# Run in a separate PowerShell process. Only the USB-connected DEV app is affected.
param([switch]$NativeTelegram, [switch]$Widgets, [switch]$NativeMediaPicker, [switch]$PersonalMonitor, [switch]$BackgroundMedia)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $root
$unmerged = @(git ls-files --unmerged)
if ($LASTEXITCODE -ne 0 -or $unmerged.Count -gt 0) {
    throw 'DEV build blocked: resolve the Git merge conflicts first.'
}
function Run([scriptblock]$Command) {
    & $Command
    if ($LASTEXITCODE -ne 0) { throw "Command failed (exit $LASTEXITCODE): $Command" }
}
# The phone always uses 8765. Never build against a stale listener or silently
# let artisan select 8766. Do not stop unknown processes automatically.
function Assert-DevPortFree {
    $listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 8765)
    $listener.ExclusiveAddressUse = $true
    try {
        $listener.Start()
    } catch {
        throw 'DEV port 8765 is already occupied. Stop the previous TRIS DEV server (Ctrl+C in its terminal), then retry. No processes were killed.'
    } finally {
        $listener.Stop()
    }
}
Assert-DevPortFree
$devCommit = [string] (git rev-parse HEAD)
if ($LASTEXITCODE -ne 0 -or $devCommit -notmatch '^[a-f0-9]{40}
$configFile = Join-Path $mobile 'capacitor.config.json'
$gradle = Join-Path $mobile 'android\gradlew.bat'
if (!(Test-Path $configFile) -or !(Test-Path $gradle)) {
    throw 'The existing local Capacitor Android project is required.'
}
if (!(Test-Path 'vendor/autoload.php')) { throw 'Run composer install in the auth worktree first.' }
if (Test-Path 'public/hot') { throw 'Stop Vite dev server in this worktree before building.' }

# Remove inherited environment overrides, including prior in-memory test settings.
# This script is intended to run in a child PowerShell process.
Get-ChildItem Env: | Where-Object {
    $_.Name -match '^(TRIS_NATIVE_TELEGRAM_|TRIS_PUSH_|APP_|DB_|SESSION_|CACHE_|QUEUE_|TELEGRAM_|STAFF_FORMS_|MOBILITY_|TRIS_MARE_|WEATHERAPI_|AWS_|REDIS_|MAIL_|BROADCAST_|FILESYSTEM_)'
} | ForEach-Object { Remove-Item ("Env:" + $_.Name) }

$env:ANDROID_HOME = "$env:LOCALAPPDATA\Android\Sdk"
if (!(Test-Path "$env:ANDROID_HOME\platforms\android-36")) { throw 'Android SDK 36 is missing.' }
$jdk = Get-ChildItem "C:\Program Files\Eclipse Adoptium" -Directory -Filter 'jdk-21*' -ErrorAction SilentlyContinue | Select-Object -First 1
if (!$jdk) { throw 'Temurin JDK 21 not found.' }
$env:JAVA_HOME = $jdk.FullName
$env:Path = "$env:JAVA_HOME\bin;$env:ANDROID_HOME\platform-tools;$env:Path"

$directory = Join-Path $root 'storage\app\mobile-dev'
New-Item -ItemType Directory -Path $directory -Force | Out-Null
foreach ($file in @('primary.sqlite','analytics.sqlite','old.sqlite','queue.sqlite')) {
    $target = Join-Path $directory $file
    if (!(Test-Path $target)) { New-Item -ItemType File -Path $target | Out-Null }
}
$dotenv = Join-Path $root '.env.mobiledev'
$utf8 = New-Object System.Text.UTF8Encoding($false)
if (!(Test-Path $dotenv)) {
    $bytes = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $key = [Convert]::ToBase64String($bytes)
    $db = $directory.Replace('\','/')
    $settings = @"
APP_NAME="TRIS DEV"
APP_ENV=mobiledev
APP_KEY=base64:$key
APP_DEBUG=true
APP_URL=http://127.0.0.1:8765
APP_LOCALE=ru
DB_CONNECTION=sqlite
DB_DATABASE="$db/primary.sqlite"
DB_ANALYTICS_DATABASE="$db/analytics.sqlite"
DB_OLD_DATABASE="$db/old.sqlite"
DB_QUEUE_DATABASE="$db/queue.sqlite"
SESSION_DRIVER=database
SESSION_COOKIE=tris_mobile_dev_session
SESSION_LIFETIME=43200
SESSION_SECURE_COOKIE=false
CACHE_STORE=array
QUEUE_CONNECTION=sync
MAIL_MAILER=array
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
TELEGRAM_BOT_TOKEN=
TELEGRAM_BOT_USERNAME=
TELEGRAM_ADMIN_CHAT_ID=
TELEGRAM_SCHEDULED_BOT_TOKEN=
TELEGRAM_ANALYTICS_BOT_TOKEN=
TELEGRAM_OPERATIONAL_OBSERVER_ENABLED=false
TELEGRAM_EVENING_INTELLIGENCE_DELIVERY_ENABLED=false
MOBILITY_STRIKE_NOTIFICATIONS_ENABLED=false
"@
    [IO.File]::WriteAllText($dotenv, $settings, $utf8)
}
$env:APP_ENV = 'mobiledev'
$env:TRIS_DEV_BUILD_SHA = $devCommit
$env:APP_CONFIG_CACHE = Join-Path $directory 'config.php'
$env:APP_ROUTES_CACHE = Join-Path $directory 'routes.php'
if ((Test-Path $env:APP_CONFIG_CACHE) -or (Test-Path $env:APP_ROUTES_CACHE)) {
    throw 'Unexpected cached mobile config or routes. Inspect the mobile-dev directory.'
}

$firebase = Join-Path $mobile 'android\app\google-services.json'
$credentials = Join-Path $directory 'firebase-service-account.json'
$env:TRIS_PUSH_ENABLED = 'false'
$env:TRIS_PUSH_REQUESTS_ENABLED = 'false'
if ((Test-Path $firebase) -and (Test-Path $credentials)) {
    $google = Get-Content $firebase -Raw | ConvertFrom-Json
    $service = Get-Content $credentials -Raw | ConvertFrom-Json
    if (!($google.client | Where-Object { $_.client_info.android_client_info.package_name -eq 'eu.trisservice.academy.dev' })) {
        throw 'Firebase Android configuration does not match the DEV package.'
    }
    if (!$google.project_info.project_id -or $google.project_info.project_id -ne $service.project_id -or $service.type -ne 'service_account') {
        throw 'Firebase Android configuration and service account must belong to the same DEV project.'
    }
    $env:TRIS_PUSH_PROJECT_ID = $google.project_info.project_id
    $env:TRIS_PUSH_ENABLED = 'true'
    $env:TRIS_PUSH_REQUESTS_ENABLED = 'true'
    Run { composer install --working-dir=tools/mobile/fcm --no-interaction }
    Set-Location $mobile
    Run { npm.cmd install @capacitor/push-notifications@8 }
    Set-Location $root
    Write-Host 'PUSH 0.2 (requests) enabled for this isolated DEV project.'
} else {
    Write-Host 'Push disabled: both DEV Firebase files are required.'
}
$telegramNativeConfig = Join-Path $directory 'telegram-login.json'
$env:TRIS_NATIVE_TELEGRAM_ENABLED = 'false'
if ($NativeTelegram) {
    if (!(Test-Path $telegramNativeConfig)) {
        [IO.File]::WriteAllText($telegramNativeConfig, '{"client_id":"8262627457"}', $utf8)
    }
    $telegramNative = Get-Content $telegramNativeConfig -Raw | ConvertFrom-Json
    if ([string]$telegramNative.client_id -ne '8262627457') { throw 'DEV Telegram client ID does not match registered Android app.' }
    $env:TRIS_NATIVE_TELEGRAM_CLIENT_ID = '8262627457'
    Run { composer install --working-dir=tools/mobile/telegram-auth --no-interaction }
    & (Join-Path $PSScriptRoot 'telegram-auth\Install-AndroidBridge.ps1') -AndroidRoot (Join-Path $mobile 'android')
    $env:TRIS_NATIVE_TELEGRAM_ENABLED = 'true'
    Write-Host 'Native Telegram DEV login enabled.'
}
& (Join-Path $PSScriptRoot 'Install-SecureActivity.ps1') -AndroidRoot (Join-Path $mobile 'android')
if ($Widgets -or $PersonalMonitor) {
    & (Join-Path $PSScriptRoot 'widgets\Install-DevWidgets.ps1') -AndroidRoot (Join-Path $mobile 'android') -Update -PersonalMonitor:$PersonalMonitor
}
if ($NativeMediaPicker) {
    & (Join-Path $PSScriptRoot 'media-picker\Install-DevMediaPicker.ps1') -AndroidRoot (Join-Path $mobile 'android')
}
if ($BackgroundMedia) {
    & (Join-Path $PSScriptRoot 'background-media\Install-DevBackgroundMedia.ps1') -AndroidRoot (Join-Path $mobile 'android')
}
Push-Location $mobile
try {
    Run { npm.cmd install @capacitor/haptics@8 --save-exact }
} finally { Pop-Location }
Run { npm.cmd ci }
if ($BackgroundMedia) {
    Run { node --test tests/JavaScript/FocusV2BackgroundMedia.test.mjs tests/JavaScript/FocusV2WorkPosition.test.mjs }
}
Run { npm.cmd run build }
# Recompile only the local DEV view cache, not production cache or app data.
$env:VIEW_COMPILED_PATH = Join-Path $directory 'compiled-views'
New-Item -ItemType Directory -Path $env:VIEW_COMPILED_PATH -Force | Out-Null
Run { php artisan view:clear --env=mobiledev }
$bootstrapOutput = @(& php tools/mobile/bootstrap-dev.php 2>&1)
$bootstrapExit = $LASTEXITCODE
$bootstrapOutput | ForEach-Object { Write-Host $_ }
if ($bootstrapExit -ne 0 -or !($bootstrapOutput | Where-Object { "$_" -eq 'TRIS_DEV_BOOTSTRAP_OK' })) {
    throw 'DEV database bootstrap did not confirm success. Android build stopped.'
}

# Temporarily configure the existing debug APK to open the local Laravel server.
# Do not commit this cleartext server URL or use it in release builds.
$original = [IO.File]::ReadAllBytes($configFile)
try {
    $config = Get-Content $configFile -Raw | ConvertFrom-Json
    if ($config.appId -ne 'eu.trisservice.academy.dev') {
        throw 'Refusing to modify a non-DEV app ID.'
    }
    $config | Add-Member -NotePropertyName server -NotePropertyValue ([pscustomobject]@{
        url = 'http://127.0.0.1:8765'
        cleartext = $true
    }) -Force
    [IO.File]::WriteAllText($configFile, ($config | ConvertTo-Json -Depth 30), $utf8)
    Set-Location $mobile
    Run { npx.cmd cap sync android }
    Set-Location (Join-Path $mobile 'android')
    Run { .\gradlew.bat assembleDebug }
    Assert-DevPortFree
    Run { adb reverse tcp:8765 tcp:8765 }
    Run { adb install -r .\app\build\outputs\apk\debug\app-debug.apk }
    Run { adb shell am force-stop eu.trisservice.academy.dev }
} finally {
    [IO.File]::WriteAllBytes($configFile, $original)
    Set-Location $root
}

Write-Host "Expected server commit: $devCommit"
Write-Host 'Check http://127.0.0.1:8765/__dev-build in the PC browser after Laravel starts.'
Write-Host 'Open TRIS DEV on the connected phone after Laravel starts.'
Write-Host 'In the PC browser, sign into the QA admin at http://127.0.0.1:8765/admin/login.'
Write-Host 'The phone can connect with the printed TRIS ID; approve it at /profile/devices.'
Write-Host 'USB-only HTTP debug build. Never distribute this APK. Ctrl+C stops Laravel.'
try {
    Assert-DevPortFree
    Run { php artisan serve --host=127.0.0.1 --port=8765 --tries=1 --no-reload --env=mobiledev }
} finally {
    adb reverse --remove tcp:8765
}
) { throw 'Cannot identify the DEV checkout.' }
$devBranch = [string] (git rev-parse --abbrev-ref HEAD)
if ($LASTEXITCODE -ne 0) { throw 'Cannot identify the DEV branch.' }
Write-Host "TRIS DEV source: $devBranch @ $devCommit"
$mobile = Join-Path $root 'mobile'
$configFile = Join-Path $mobile 'capacitor.config.json'
$gradle = Join-Path $mobile 'android\gradlew.bat'
if (!(Test-Path $configFile) -or !(Test-Path $gradle)) {
    throw 'The existing local Capacitor Android project is required.'
}
if (!(Test-Path 'vendor/autoload.php')) { throw 'Run composer install in the auth worktree first.' }
if (Test-Path 'public/hot') { throw 'Stop Vite dev server in this worktree before building.' }

# Remove inherited environment overrides, including prior in-memory test settings.
# This script is intended to run in a child PowerShell process.
Get-ChildItem Env: | Where-Object {
    $_.Name -match '^(TRIS_NATIVE_TELEGRAM_|TRIS_PUSH_|APP_|DB_|SESSION_|CACHE_|QUEUE_|TELEGRAM_|STAFF_FORMS_|MOBILITY_|TRIS_MARE_|WEATHERAPI_|AWS_|REDIS_|MAIL_|BROADCAST_|FILESYSTEM_)'
} | ForEach-Object { Remove-Item ("Env:" + $_.Name) }

$env:ANDROID_HOME = "$env:LOCALAPPDATA\Android\Sdk"
if (!(Test-Path "$env:ANDROID_HOME\platforms\android-36")) { throw 'Android SDK 36 is missing.' }
$jdk = Get-ChildItem "C:\Program Files\Eclipse Adoptium" -Directory -Filter 'jdk-21*' -ErrorAction SilentlyContinue | Select-Object -First 1
if (!$jdk) { throw 'Temurin JDK 21 not found.' }
$env:JAVA_HOME = $jdk.FullName
$env:Path = "$env:JAVA_HOME\bin;$env:ANDROID_HOME\platform-tools;$env:Path"

$directory = Join-Path $root 'storage\app\mobile-dev'
New-Item -ItemType Directory -Path $directory -Force | Out-Null
foreach ($file in @('primary.sqlite','analytics.sqlite','old.sqlite','queue.sqlite')) {
    $target = Join-Path $directory $file
    if (!(Test-Path $target)) { New-Item -ItemType File -Path $target | Out-Null }
}
$dotenv = Join-Path $root '.env.mobiledev'
$utf8 = New-Object System.Text.UTF8Encoding($false)
if (!(Test-Path $dotenv)) {
    $bytes = New-Object byte[] 32
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
    $key = [Convert]::ToBase64String($bytes)
    $db = $directory.Replace('\','/')
    $settings = @"
APP_NAME="TRIS DEV"
APP_ENV=mobiledev
APP_KEY=base64:$key
APP_DEBUG=true
APP_URL=http://127.0.0.1:8765
APP_LOCALE=ru
DB_CONNECTION=sqlite
DB_DATABASE="$db/primary.sqlite"
DB_ANALYTICS_DATABASE="$db/analytics.sqlite"
DB_OLD_DATABASE="$db/old.sqlite"
DB_QUEUE_DATABASE="$db/queue.sqlite"
SESSION_DRIVER=database
SESSION_COOKIE=tris_mobile_dev_session
SESSION_LIFETIME=43200
SESSION_SECURE_COOKIE=false
CACHE_STORE=array
QUEUE_CONNECTION=sync
MAIL_MAILER=array
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
TELEGRAM_BOT_TOKEN=
TELEGRAM_BOT_USERNAME=
TELEGRAM_ADMIN_CHAT_ID=
TELEGRAM_SCHEDULED_BOT_TOKEN=
TELEGRAM_ANALYTICS_BOT_TOKEN=
TELEGRAM_OPERATIONAL_OBSERVER_ENABLED=false
TELEGRAM_EVENING_INTELLIGENCE_DELIVERY_ENABLED=false
MOBILITY_STRIKE_NOTIFICATIONS_ENABLED=false
"@
    [IO.File]::WriteAllText($dotenv, $settings, $utf8)
}
$env:APP_ENV = 'mobiledev'
$env:APP_CONFIG_CACHE = Join-Path $directory 'config.php'
$env:APP_ROUTES_CACHE = Join-Path $directory 'routes.php'
if ((Test-Path $env:APP_CONFIG_CACHE) -or (Test-Path $env:APP_ROUTES_CACHE)) {
    throw 'Unexpected cached mobile config or routes. Inspect the mobile-dev directory.'
}

$firebase = Join-Path $mobile 'android\app\google-services.json'
$credentials = Join-Path $directory 'firebase-service-account.json'
$env:TRIS_PUSH_ENABLED = 'false'
$env:TRIS_PUSH_REQUESTS_ENABLED = 'false'
if ((Test-Path $firebase) -and (Test-Path $credentials)) {
    $google = Get-Content $firebase -Raw | ConvertFrom-Json
    $service = Get-Content $credentials -Raw | ConvertFrom-Json
    if (!($google.client | Where-Object { $_.client_info.android_client_info.package_name -eq 'eu.trisservice.academy.dev' })) {
        throw 'Firebase Android configuration does not match the DEV package.'
    }
    if (!$google.project_info.project_id -or $google.project_info.project_id -ne $service.project_id -or $service.type -ne 'service_account') {
        throw 'Firebase Android configuration and service account must belong to the same DEV project.'
    }
    $env:TRIS_PUSH_PROJECT_ID = $google.project_info.project_id
    $env:TRIS_PUSH_ENABLED = 'true'
    $env:TRIS_PUSH_REQUESTS_ENABLED = 'true'
    Run { composer install --working-dir=tools/mobile/fcm --no-interaction }
    Set-Location $mobile
    Run { npm.cmd install @capacitor/push-notifications@8 }
    Set-Location $root
    Write-Host 'PUSH 0.2 (requests) enabled for this isolated DEV project.'
} else {
    Write-Host 'Push disabled: both DEV Firebase files are required.'
}
$telegramNativeConfig = Join-Path $directory 'telegram-login.json'
$env:TRIS_NATIVE_TELEGRAM_ENABLED = 'false'
if ($NativeTelegram) {
    if (!(Test-Path $telegramNativeConfig)) {
        [IO.File]::WriteAllText($telegramNativeConfig, '{"client_id":"8262627457"}', $utf8)
    }
    $telegramNative = Get-Content $telegramNativeConfig -Raw | ConvertFrom-Json
    if ([string]$telegramNative.client_id -ne '8262627457') { throw 'DEV Telegram client ID does not match registered Android app.' }
    $env:TRIS_NATIVE_TELEGRAM_CLIENT_ID = '8262627457'
    Run { composer install --working-dir=tools/mobile/telegram-auth --no-interaction }
    & (Join-Path $PSScriptRoot 'telegram-auth\Install-AndroidBridge.ps1') -AndroidRoot (Join-Path $mobile 'android')
    $env:TRIS_NATIVE_TELEGRAM_ENABLED = 'true'
    Write-Host 'Native Telegram DEV login enabled.'
}
& (Join-Path $PSScriptRoot 'Install-SecureActivity.ps1') -AndroidRoot (Join-Path $mobile 'android')
if ($Widgets -or $PersonalMonitor) {
    & (Join-Path $PSScriptRoot 'widgets\Install-DevWidgets.ps1') -AndroidRoot (Join-Path $mobile 'android') -Update -PersonalMonitor:$PersonalMonitor
}
if ($NativeMediaPicker) {
    & (Join-Path $PSScriptRoot 'media-picker\Install-DevMediaPicker.ps1') -AndroidRoot (Join-Path $mobile 'android')
}
if ($BackgroundMedia) {
    & (Join-Path $PSScriptRoot 'background-media\Install-DevBackgroundMedia.ps1') -AndroidRoot (Join-Path $mobile 'android')
}
Push-Location $mobile
try {
    Run { npm.cmd install @capacitor/haptics@8 --save-exact }
} finally { Pop-Location }
Run { npm.cmd ci }
if ($BackgroundMedia) {
    Run { node --test tests/JavaScript/FocusV2BackgroundMedia.test.mjs tests/JavaScript/FocusV2WorkPosition.test.mjs }
}
Run { npm.cmd run build }
$bootstrapOutput = @(& php tools/mobile/bootstrap-dev.php 2>&1)
$bootstrapExit = $LASTEXITCODE
$bootstrapOutput | ForEach-Object { Write-Host $_ }
if ($bootstrapExit -ne 0 -or !($bootstrapOutput | Where-Object { "$_" -eq 'TRIS_DEV_BOOTSTRAP_OK' })) {
    throw 'DEV database bootstrap did not confirm success. Android build stopped.'
}

# Temporarily configure the existing debug APK to open the local Laravel server.
# Do not commit this cleartext server URL or use it in release builds.
$original = [IO.File]::ReadAllBytes($configFile)
try {
    $config = Get-Content $configFile -Raw | ConvertFrom-Json
    if ($config.appId -ne 'eu.trisservice.academy.dev') {
        throw 'Refusing to modify a non-DEV app ID.'
    }
    $config | Add-Member -NotePropertyName server -NotePropertyValue ([pscustomobject]@{
        url = 'http://127.0.0.1:8765'
        cleartext = $true
    }) -Force
    [IO.File]::WriteAllText($configFile, ($config | ConvertTo-Json -Depth 30), $utf8)
    Set-Location $mobile
    Run { npx.cmd cap sync android }
    Set-Location (Join-Path $mobile 'android')
    Run { .\gradlew.bat assembleDebug }
    Run { adb reverse tcp:8765 tcp:8765 }
    Run { adb install -r .\app\build\outputs\apk\debug\app-debug.apk }
} finally {
    [IO.File]::WriteAllBytes($configFile, $original)
    Set-Location $root
}

Write-Host 'Open TRIS DEV on the connected phone after Laravel starts.'
Write-Host 'In the PC browser, sign into the QA admin at http://127.0.0.1:8765/admin/login.'
Write-Host 'The phone can connect with the printed TRIS ID; approve it at /profile/devices.'
Write-Host 'USB-only HTTP debug build. Never distribute this APK. Ctrl+C stops Laravel.'
try {
    Run { php artisan serve --host=127.0.0.1 --port=8765 --no-reload --env=mobiledev }
} finally {
    adb reverse --remove tcp:8765
}
