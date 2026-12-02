# TRIS 1.0 Android pilot

The build script creates an independent Capacitor project in LOCALAPPDATA, not the
DEV mobile directory. It uses installed Capacitor versions, signs a release APK
with the permanent keystore, and verifies the registered certificate digest.
It does not deploy Laravel, touch the database, or contain the client secret.

Run from the root of the updated Windows checkout:

    powershell.exe -NoProfile -File tools/mobile/Build-Preview.ps1

Prerequisites: existing mobile npm dependencies, Android SDK, JDK 21,
the registered keystore under ~/.tris-signing and its password.
Output path is printed on success. Never commit or share the keystore.
The build script and native bridge still require execution on Windows.

Server: review the complete branch against the deployed SHA; do not
replace production with mobiledev. Follow academy-production-update.md,
review pending migrations (including TRIS ID/device links and Focus data),
back up, build matching Vite assets, and use the exact reviewed release.
Install tools/mobile/telegram-auth Composer dependencies. Configure in the
private server environment:

    TRIS_MOBILE_PREVIEW_ENABLED=false
    TRIS_MOBILE_PREVIEW_USER_IDS=<comma-separated approved internal user IDs>
    TRIS_PREVIEW_TELEGRAM_CLIENT_ID=8702192462
    TRIS_PREVIEW_TELEGRAM_CLIENT_SECRET=<BotFather client secret>

Keep APP_ENV=production, APP_DEBUG=false, secure HTTPS sessions. Do not
enable TRIS_NATIVE_TELEGRAM_ENABLED or DEV push services for this pilot.
After all tests and deployment checks, enable the preview flag and clear
config cache. Telegram authorization starts in the external browser, uses
server-side PKCE and returns via registered HTTPS Android App Link. Provider
compatibility with the native redirect must be verified; if it rejects the
manual OAuth flow, use the existing TRIS ID device approval as the fallback.
The preview login route sets a pending session marker for device approval;
only approved allowlisted users gain the new home and dock. Ordinary
sessions and other users retain the normal site. The preview is a limited
pilot; pages with separate DEV-only guards are not automatically enabled.
Do not enable experimental role impersonation or DEV native bearer login.

Acceptance: test disabled flag, regular browser, allowed and unlisted
employees, invalid/expired/replayed code, logout, birthday, own records,
calendar permissions, and actual Android App Link verification:
    adb shell pm get-app-links eu.trisservice.academy
The pilot does not include production FCM. No APK should be sent until
the selected user can log in and the actual birthday experience is verified.
