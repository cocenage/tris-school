# TRIS 1.0 production pilot: authentication groundwork

This is backend groundwork, NOT a distributable APK or a deployment.
The old native SDK remains DEV-only. The pilot uses the documented Telegram
authorization-code flow with server-generated state and S256 PKCE, a confidential
server-side exchange, verified RS256 claims, and explicit approved-user allowlisting.
No new accounts are created by the pilot. The UI and Android callback bridge are
not connected yet; provider compatibility with the native redirect must be checked
on a signed device before activation.

- Android application ID: eu.trisservice.academy
- Client ID: 8702192462
- Redirect: https://app188385556-login.tg.dev/tglogin
- SHA-256: 8F:E0:0F:9B:1D:C4:4D:2B:29:D7:5B:CE:03:DF:01:CC:4F:D9:71:43:86:92:98:BD:9B:92:BA:C3:8C:66:A0:0B

Keep TRIS_MOBILE_PREVIEW_ENABLED=false until the full pilot is reviewed.
Set TRIS_MOBILE_PREVIEW_USER_IDS to the comma-separated internal database IDs
of approved pilot staff; never use an unrestricted wildcard.
TRIS_PREVIEW_TELEGRAM_CLIENT_SECRET is a server-only secret, not the bot token.
Never ship it or the keystore in the app or commit it to Git.
Keep APP_ENV=production, APP_DEBUG=false, HTTPS and secure cookies.
Install the existing isolated JWT library before testing the verifier.
Run the PreviewTelegramLoginTest and NativeTelegramLoginTest suites against
the isolated test database. Do not run these tests against production.
No schema change is needed for this auth groundwork itself.
