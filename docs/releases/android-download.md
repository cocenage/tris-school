# Public Android download

Stable public URL: https://academy.trisservice.eu/download
The profile's Data tab includes the About app card. No new dock or login entry.
The download is intentionally unavailable until a verified production APK is ready.

1. Verify the signed production APK with apksigner, confirm package
   eu.trisservice.academy, signing certificate, versionCode and compatibility with
   the existing release; ensure actual production login works for intended employees.
   The current preview builder targets a limited allowlisted pilot, not public rollout.
2. On the production server create storage/app/releases and upload the verified
   APK there under a temporary name, then atomically rename to TRIS-Academy.apk.
   Keep files out of git and outside the public directory. Verify SHA-256 after transfer.
3. Set TRIS_ANDROID_DOWNLOAD_VERSION to the actual version in the private environment
   and TRIS_ANDROID_DOWNLOAD_ENABLED=true. Refresh Laravel's configuration cache.
4. Verify /download and /download/android from an unauthenticated Android browser,
   and verify navigation and download behavior inside the actual Android app.
5. For updates repeat the verification and upload process. Disable the flag first
   if withdrawing or replacing a release; the page stays available while downloads
   are disabled. Keep signing keys private. Never publish DEV or pilot APKs here.

The configured version describes the server release, not the user's installed APK.
