# Generated resources only. Reuse the site's SVG and CSS source at each DEV build.
param([Parameter(Mandatory=$true)][string]$Module)
$ErrorActionPreference = 'Stop'
$assets = Join-Path $Module 'src\main\assets\tris-design'
& node (Join-Path $PSScriptRoot 'Export-SiteDesign.cjs') $assets
if ($LASTEXITCODE -ne 0) { throw 'Site design asset export failed.' }
# The site imports Manrope from Google Fonts; native Android needs TTF, not WOFF2.
# Pin the official binary to the upstream onboarding revision and verified checksum.
$cache = Join-Path $env:LOCALAPPDATA 'TRIS\widget-font-cache'
New-Item -ItemType Directory -Path $cache -Force | Out-Null
$font = Join-Path $cache 'manrope-8f9a401.ttf'
$license = Join-Path $cache 'OFL-8f9a401.txt'
$hash = 'D0639BE45D0AF36E798172419D7BD173C4BD4F29E2B76CBB69DB1D11BF8B0A40'
$base = 'https://raw.githubusercontent.com/google/fonts/8f9a401dbb3793e0d1264b15d96aa253f05280f5/ofl/manrope/'
if (!(Test-Path $font)) {
    Invoke-WebRequest -UseBasicParsing -Uri ($base + 'Manrope%5Bwght%5D.ttf') -OutFile ($font + '.tmp')
    if ((Get-FileHash ($font + '.tmp') -Algorithm SHA256).Hash -ne $hash) { Remove-Item ($font + '.tmp'); throw 'Manrope checksum mismatch.' }
    Move-Item ($font + '.tmp') $font
}
if ((Get-FileHash $font -Algorithm SHA256).Hash -ne $hash) { throw 'Cached Manrope checksum mismatch.' }
if (!(Test-Path $license)) {
    Invoke-WebRequest -UseBasicParsing -Uri ($base + 'OFL.txt') -OutFile $license
}
Copy-Item $font (Join-Path $assets 'manrope.ttf') -Force
Copy-Item $license (Join-Path $assets 'Manrope-OFL.txt') -Force
