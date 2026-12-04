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

The existing authorized GET /focus/pulse?focus=1&planner_date=YYYY-MM-DD&scope=mine is fetched in WebView using the existing session, on page open/resume and every 30 seconds while visible. Only the displayed fields are passed to native. No credentials or new API. Native memory has a best-effort maximum age of twenty minutes; navigation, logout submit, unauthorized fetch and offline clear the projection. No durable snapshot is written. Launcher RemoteViews may retain their last rendering after process death, OS suspension, or force stop: do not use real employee data. W.3 schedules unique periodic WorkManager refresh every 15 minutes using the existing WebView cookie for the fixed loopback endpoint. No redirects, no Set-Cookie installation, no credential persistence by the widget. A generation ticket rejects responses from before logout or a later foreground refresh. On process restart the in-memory authorization gate is closed; open Academy again. Background timing and expiry are best effort; robust account-switch/revocation, exact widget privacy, inline task completion and Planner calendar/team scopes are not complete. W.4 renders the existing date typography, greeting, Pulse, two-line task labels and times. Planner header opens the existing Planner; eligible task rows open their server-provided read-only task routes. Other rows and Pulse open the existing app views. Widget taps use an allowlisted DEV intent and do not bypass server authorization. Individual Pulse fragment links, full calendar navigation and visual parity still require work. Android build/device acceptance is mandatory.

Verify all three widgets on DEV: sign in, view current pulse and personal planner, change task on the existing app, check refresh, resize, theme, logout, offline, process death. No production changes or migrations.

W.3 acceptance: with synthetic DEV data, minimize Academy, change a task from the local admin, allow a periodic refresh or trigger the job via Android debugging, verify a refreshed snapshot. Test logout during a request, missing cookie, server 403, offline, process death. `SessionGateSmoke.kt` is a pure Kotlin regression scenario; run with `WidgetSessionGate.kt`. No production rollout.

## W.4 visual parity pass
The DEV installer generates SVG assets and typography/color tokens from the current Blade components and Pulse.vue. Manrope TTF comes from a pinned Google Fonts upstream revision (SHA256 checked, OFL included, cached locally); first build needs internet for the font and AndroidSVG dependency. Native drawing uses these resources and preserves the original Pulse accent spans, full date composition, task icons and dashed separators. Dark mode uses an adapted palette; compact widget size requires limited line counts and higher minimum heights. Original journal mascot resources are exported but no new mascot location is invented. Bitmap text uses accessible descriptions and section/task click targets, not a fully interactive HTML view. Individual Pulse icon spans/links and full calendar remain outstanding. No claim of pixel equivalence until comparison on-device. Generated assets are not committed.

### Shared outer shape
All three DEV widgets and their initial loading layout use the same 36dp radius, the compact end of the current Planner CSS clamp (36–50px). The drawable supplies rounded corners before Android 12 as well; Glance marks the root as the widget background and requests the same corner radius on Android 12+. The launcher may still impose its own clipping or insets. Keep all three shapes aligned and check small/large sizes in light and dark themes on Nothing.

### Standalone Planner
The Planner-only widget omits the large Focus date header and uses the freed height for task/event rows. The standalone Planner has no heading and uses a Glance LazyColumn of all task/event rows, so vertical scrolling can expose rows outside the visible viewport. Default fallback minHeight is 112dp, minResizeHeight is 80dp, resizeMode stays vertical with no maximum height specified; the launcher controls actual grid sizes. Focus and combined widgets retain their original date header; all three retain the shared outer shape. Empty state and rows still open the existing app. Horizontal row action swipes are not supported by RemoteViews. After APK reinstall, remove and re-add the widget if the launcher retains old provider sizing metadata. Verify long lists, scrolling across refreshes and physical resizing on Nothing. Full calendar interaction is still outstanding.
