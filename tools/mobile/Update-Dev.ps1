# Refresh the isolated USB DEV backend without restarting PHP or rebuilding Android.
param([switch]$NoPull, [switch]$NoAppRestart)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
Set-Location $root

function Run([scriptblock]$Command) {
    & $Command
    if ($LASTEXITCODE -ne 0) { throw "Command failed (exit $LASTEXITCODE): $Command" }
}
$directory = Join-Path $root 'storage\app\mobile-dev'
if (!(Test-Path '.env.mobiledev' -PathType Leaf) -or !(Test-Path $directory -PathType Container)) {
    throw 'Existing isolated DEV environment required. Run Start-Dev.ps1 first.'
}
if (!(Test-Path 'vendor/autoload.php') -or (Test-Path 'public/hot')) {
    throw 'Missing PHP dependencies or active Vite hot file. Resolve before updating.'
}
try {
    $diagnostic = Invoke-RestMethod -Uri 'http://127.0.0.1:8765/__dev-build' -TimeoutSec 5
} catch {
    throw 'DEV server is not reachable on port 8765. In another terminal run: powershell -ExecutionPolicy Bypass -File .\tools\mobile\Start-Dev.ps1 -ServerOnly. No APK rebuild is needed.'
}
if ($diagnostic.environment -ne 'mobiledev' -or $diagnostic.commit -notmatch '^[a-f0-9]{40}$') {
    throw 'Port 8765 is not the expected TRIS DEV server.'
}
# Verify the HTTP server actually serves this worktree, not another checkout.
$token = [Guid]::NewGuid().ToString('N')
$name = "tris-dev-probe-$token.txt"
$probe = Join-Path $root "public\$name"
try {
    [IO.File]::WriteAllText($probe, $token)
    $response = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:8765/$name" -TimeoutSec 5
    if ($response.Content -cne $token) { throw 'DEV server is serving a different checkout.' }
} finally {
    Remove-Item -LiteralPath $probe -ErrorAction SilentlyContinue
}
$unmerged = @(git ls-files --unmerged)
if ($LASTEXITCODE -ne 0 -or $unmerged.Count -gt 0) { throw 'Resolve Git conflicts first.' }
$branch = [string](git rev-parse --abbrev-ref HEAD)
if ($LASTEXITCODE -ne 0 -or $branch -ne 'integration/tris-academy-1.1-core-source') {
    throw 'Switch to the Academy 1.1 integration branch first.'
}
$before = [string](git rev-parse HEAD)
if ($LASTEXITCODE -ne 0) { throw 'Cannot identify current checkout.' }
if (!$NoPull) { Run { git pull --ff-only origin integration/tris-academy-1.1-core-source } }
$after = [string](git rev-parse HEAD)
if ($LASTEXITCODE -ne 0) { throw 'Cannot identify updated checkout.' }
$changed = @(git diff --name-only $before $after)
if ($LASTEXITCODE -ne 0) { throw 'Cannot inspect changes.' }

# Mirror Start-Dev isolation. Never inherit a production DB or service override.
Get-ChildItem Env: | Where-Object {
    $_.Name -match '^(TRIS_NATIVE_TELEGRAM_|TRIS_PUSH_|APP_|DB_|SESSION_|CACHE_|QUEUE_|TELEGRAM_|STAFF_FORMS_|MOBILITY_|TRIS_MARE_|WEATHERAPI_|AWS_|REDIS_|MAIL_|BROADCAST_|FILESYSTEM_|VIEW_COMPILED_PATH$)'
} | ForEach-Object { Remove-Item ("Env:" + $_.Name) }
$env:APP_ENV = 'mobiledev'
$env:TRIS_DEV_BUILD_SHA = $after
$env:APP_CONFIG_CACHE = Join-Path $directory 'config.php'
$env:APP_ROUTES_CACHE = Join-Path $directory 'routes.php'
$env:VIEW_COMPILED_PATH = Join-Path $directory 'compiled-views'
if ((Test-Path $env:APP_CONFIG_CACHE) -or (Test-Path $env:APP_ROUTES_CACHE)) {
    throw 'Unexpected cached mobile config or routes. Inspect mobile-dev first.'
}
New-Item -ItemType Directory -Path $env:VIEW_COMPILED_PATH -Force | Out-Null
if ($changed -contains 'composer.lock' -or $changed -contains 'composer.json') {
    Run { composer install --no-interaction }
}
# This existing bootstrap checks environment, exact SQLite paths and Telegram
# isolation BEFORE migrating. It preserves the existing QA account password.
$bootstrapOutput = @(& php tools/mobile/bootstrap-dev.php 2>&1)
$bootstrapExit = $LASTEXITCODE
$bootstrapOutput | ForEach-Object { Write-Host $_ }
if ($bootstrapExit -ne 0 -or !($bootstrapOutput | Where-Object { "$_" -eq 'TRIS_DEV_BOOTSTRAP_OK' })) {
    throw 'DEV database bootstrap failed; app refresh cancelled.'
}
if (!(Test-Path 'node_modules/vite/package.json') -or $changed -contains 'package-lock.json' -or $changed -contains 'package.json') {
    Run { npm.cmd ci }
}
Run { npm.cmd run build }
Run { php artisan view:clear --env=mobiledev }

# Record the web build separately from the launch/APK baseline. The running
# PHP process retains its original environment variable until restarted.
$record = @{ launch_commit = $diagnostic.commit; web_commit = $after } | ConvertTo-Json -Compress
[IO.File]::WriteAllText((Join-Path $directory 'web-build.json'), $record)

$native = @(git diff --name-only $diagnostic.commit $after)
if ($LASTEXITCODE -eq 0 -and @($native | Where-Object { $_ -match '^tools/mobile/(brand/|widgets/|media-download/|media-picker/|background-media/|telegram-auth/|Install-SecureActivity\.ps1)|^mobile/' }).Count -gt 0) {
    Write-Warning 'Native files differ from the launch baseline. APK rebuild required to test those changes; web update is still usable.'
}
if (!$NoAppRestart) {
    $adb = Join-Path $env:LOCALAPPDATA 'Android\Sdk\platform-tools\adb.exe'
    if (!(Test-Path $adb)) { $adb = (Get-Command adb -ErrorAction Stop).Source }
    Run { & $adb reverse tcp:8765 tcp:8765 }
    Run { & $adb shell am force-stop eu.trisservice.academy.dev }
    Run { & $adb shell am start -n eu.trisservice.academy.dev/.MainActivity }
}
Write-Host "DEV web updated: $after"
Write-Host 'PHP server left running; APK unchanged.'
