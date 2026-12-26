# TRIS page links — Android App Links

The page-copy action copies the current HTTPS page URL, without query parameters or fragments. In DEV it copies the current loopback URL; that URL is not a shareable production link. Authorization remains on the destination route. No Telegram callback, device pairing token, or signed URL should be copied.

## Production setup (not yet verified)

The tracked `tools/mobile/Build-Preview.ps1` now installs the matching Capacitor App plugin and adds the Academy host filter separately from the Telegram OAuth filter. Run it from the updated Windows checkout to generate a signed pilot. The current build verifies the release package `eu.trisservice.academy` against its registered certificate fingerprint; obtain the final colon-separated SHA-256 from the signed APK with `apksigner verify --print-certs` before setting server configuration. The DEV package is deliberately not registered for the production domain.

For ordinary Academy page links, the runtime preserves the destination through the pilot login and the server consumes it once after approved authentication. Route policies still apply. Query strings and fragments are not carried through this flow; OAuth, decision-grant, attachment/media and other sensitive links remain on their existing dedicated flows. The generated manifest limits the host association to the ordinary screen path groups; the runtime further limits accepted routes. No in-page “Open in Academy” banner is injected into Telegram or other browsers; verified Android links remain supported. An in-app browser may require opening a shared link externally.

The browser copy/selection wrapper now exempts approved administrators; native capture protection remains unchanged in this change.

1. Use the actual production HTTPS host used by the Capacitor WebView. Obtain the release application ID and SHA-256 fingerprint of the certificate signing the installed APK (Play App Signing certificate if distributed by Play). Do not use the DEV package or debug certificate in production.
2. Set TRIS_ANDROID_APP_LINK_PACKAGE and TRIS_ANDROID_APP_LINK_SHA256 on Laravel. For multiple fingerprints use comma-separated values. Run php artisan config:cache. Verify the exact public URL https://<host>/.well-known/assetlinks.json returns 200 JSON without redirects, cookies, authentication or a proxy/static-file override.
3. The pilot build script performs installation and synchronization automatically. The generated DEV project is local and is not registered for production App Links.
4. The pilot build script generates an independent intent filter in MainActivity, using the production host:

```xml
<intent-filter android:autoVerify="true">
    <action android:name="android.intent.action.VIEW" />
    <category android:name="android.intent.category.DEFAULT" />
    <category android:name="android.intent.category.BROWSABLE" />
    <data android:scheme="https" android:host="PRODUCTION_HOST" />
</intent-filter>
```

Keep the Telegram login callback filter separate and preserve the existing singleTask / onNewIntent handling. Rebuild and install the signed APK. The runtime in public/js/tris-page-links.js listens for App.appUrlOpen and App.getLaunchUrl, validates same-origin HTTPS URLs, and navigates the WebView. The WebView must load the same production HTTPS origin, not a localhost bundle; a later bundled API client will need a dedicated route resolver.

5. Verify on an Android 12+ device:
   - adb shell pm verify-app-links --re-verify APPLICATION_ID
   - adb shell pm get-app-links APPLICATION_ID
   - adb shell am start -a android.intent.action.VIEW -c android.intent.category.BROWSABLE -d "https://PRODUCTION_HOST/home/instructions"

Test from Telegram and other apps, with TRIS running and stopped, signed in and signed out, authorized and unauthorized roles, and a non-installed device (browser fallback). Check an actual apartment and instruction link and a Filament record link. Verify post-login return to the requested page for both Telegram OAuth and TRIS ID. User app-link preferences and in-app browsers can override OS routing.

The server association is deliberately disabled (404) when production values are not configured. No production host, package or fingerprint is guessed. The local USB build cannot prove real external HTTPS routing. Do not mark this feature release-ready before verifying the signed APK and domain.

## Telegram pilot button

The existing bot menu remains a Mini App. A regular inline URL button in a private message, rather than a `web_app` button, can hand an ordinary HTTPS page link to Android. The in-app browser or device preferences may still keep the link in Telegram.

Use the isolated administrator-only preview command (no send by default):

```sh
php artisan telegram:academy-app-link-preview ADMIN_ID
php artisan telegram:academy-app-link-preview ADMIN_ID --page=tasks
````

Only after explicit approval to send to that administrator, add `--send`. One message with a single ordinary URL button will be sent; no bot menu, global notification rules, or Mini App settings are changed. Do not retry an uncertain delivery before checking the recipient chat. Verify the signed package and live asset association from the production setup above before expecting a native launch. On the phone, test both home and tasks with the app installed, including a cold start; repeat without the app to confirm browser fallback.
