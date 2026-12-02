# TRIS Android Widgets — W.4 DEV only

Three native widgets: Focus, Planner, Focus + Planner. Vertical resize only. Four-cell default width is controlled by the launcher.

From the updated checkout, stop Gradle builds and run:
```powershell
powershell.exe -NoProfile -File tools/mobile/widgets/Install-DevWidgets.ps1 -AndroidRoot mobile/android -Update
Push-Location mobile/android
.\gradlew.bat assembleDebug
Pop-Location
```

The installer backs up the generated module and MainActivity before updating, refuses non-DEV package IDs, and preserves existing Gradle wiring and activity code. Run it after any native Telegram installer (which regenerates MainActivity). Start the existing isolated mobiledev server using Start-Dev.ps1 -Widgets (preserve -NativeTelegram if previously used); open Academy and sign in with synthetic test data. This bridge is restricted to http://127.0.0.1:8765 and the DEV package. No release integration.

The existing authorized GET /focus/pulse?focus=1&planner_date=YYYY-MM-DD&scope=mine is fetched in WebView using the existing session, on page open/resume and every 30 seconds while visible. Only the displayed fields are passed to native. No credentials or new API. Native memory has a best-effort maximum age of twenty minutes; navigation, logout submit, unauthorized fetch and offline clear the projection. No durable snapshot is written. Launcher RemoteViews may retain their last rendering after process death, OS suspension, or force stop: do not use real employee data. W.3 schedules unique periodic WorkManager refresh every 15 minutes using the existing WebView cookie for the fixed loopback endpoint. No redirects, no Set-Cookie installation, no credential persistence by the widget. A generation ticket rejects responses from before logout or a later foreground refresh. On process restart the in-memory authorization gate is closed; open Academy again. Background timing and expiry are best effort; robust account-switch/revocation, exact widget privacy, inline task completion and Planner calendar/team scopes are not complete. W.4 renders the existing date typography, greeting, Pulse, two-line task labels and times. Planner header opens the existing Planner; eligible task rows open their server-provided read-only task routes. Other rows and Pulse open the existing app views. Widget taps use an allowlisted DEV intent and do not bypass server authorization. Individual Pulse fragment links, full calendar navigation, icons and visual parity still require work. Android build/device acceptance is mandatory.

Verify all three widgets on DEV: sign in, view current pulse and personal planner, change task on the existing app, check refresh, resize, theme, logout, offline, process death. No production changes or migrations.

W.3 acceptance: with synthetic DEV data, minimize Academy, change a task from the local admin, allow a periodic refresh or trigger the job via Android debugging, verify a refreshed snapshot. Test logout during a request, missing cookie, server 403, offline, process death. `SessionGateSmoke.kt` is a pure Kotlin regression scenario; run with `WidgetSessionGate.kt`. No production rollout.
