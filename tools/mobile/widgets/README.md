# TRIS Android Widgets — W.2 DEV only

Three native widgets: Focus, Planner, Focus + Planner. Vertical resize only. Four-cell default width is controlled by the launcher.

From the updated checkout, stop Gradle builds and run:
```powershell
powershell.exe -NoProfile -File tools/mobile/widgets/Install-DevWidgets.ps1 -AndroidRoot mobile/android -Update
Push-Location mobile/android
.\gradlew.bat assembleDebug
Pop-Location
```

The installer backs up the generated module and MainActivity before updating, refuses non-DEV package IDs, and preserves existing Gradle wiring and activity code. Run it after any native Telegram installer (which regenerates MainActivity). Start the existing isolated mobiledev server using Start-Dev.ps1 -Widgets (preserve -NativeTelegram if previously used); open Academy and sign in with synthetic test data. This bridge is restricted to http://127.0.0.1:8765 and the DEV package. No release integration.

The existing authorized GET /focus/pulse?focus=1&planner_date=YYYY-MM-DD&scope=mine is fetched in WebView using the existing session, on page open/resume and every 30 seconds while visible. Only the displayed fields are passed to native. No credentials or new API. Native memory expires after two minutes; navigation, logout submit, unauthorized fetch and offline clear the projection. No durable snapshot is written. Launcher RemoteViews may retain their last rendering after process death, OS suspension, or force stop: do not use real employee data. Background refresh, robust account-switch/revocation, exact widget privacy, task actions, Planner calendar/team scopes, and deep links are not complete. Tap opens the app. Android build/device acceptance is mandatory.

Verify all three widgets on DEV: sign in, view current pulse and personal planner, change task on the existing app, check refresh, resize, theme, logout, offline, process death. No production changes or migrations.
