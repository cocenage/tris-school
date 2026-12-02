# Academy UI 1.0 web rollout

The deployed pilot already contains the UI assets. This hotfix separates the
approved-user shell and Focus API from the mobile pilot login session.
It does not change login, allowlists, DEV services, push, databases, migrations,
or the Android package.

The new flag defaults to false. Verify the patch with AcademyUiTest,
FocusTaskCompletionTest, PulseApiTest and PreviewTelegramLoginTest on isolated
test databases. Check Blade compilation and authenticated browser navigation
for each supported role. Build and verify commit-matched Vite assets under the
existing release procedure before deployment (no JS/CSS source changes).

Deploy the tested commit with the flag still disabled; no maintenance or queue
restart is required solely for these request-time UI changes. Use an atomic
release switch where available. On shared hosting verify actual deployment
capabilities; do not claim atomicity for an in-place checkout. Enable
TRIS_UI_V1_ENABLED=true only after the code is present. Refresh the config
cache as appropriate, confirm new requests see the flag and reload the browser.
If UI smoke fails, turn the flag off and refresh config again. Existing
allowed mobile pilot sessions keep their UI when the web flag is off.
