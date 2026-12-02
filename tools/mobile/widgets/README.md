# TRIS Android Widgets — W.1 DEV scaffold

Base examined: `feature/tris-1.0-unified-dev` in `cocenage/tris-school`.
The generated Android project is local; tracked native templates are already under `tools/mobile`.

Three providers: Focus, Planner, Focus + Planner. Default width is four launcher cells, vertical resize only. Android launchers control actual grid width; four cells do not guarantee full width on a five-column grid. Final sizing and appearance require a device check.

The module uses the Kotlin version already declared by the Telegram native SDK (2.3.0) and Glance 1.1.1. Gradle/AGP compatibility is not verified. The installer only accepts `eu.trisservice.academy.dev` and fails on existing module/integration. It does not run migrations, servers, install an APK, or modify production/release build scripts.

In a clean dedicated DEV worktree, after reviewing changes, place the files under `tools/mobile/widgets` and run from the project root:

```powershell
powershell.exe -NoProfile -File tools/mobile/widgets/Install-DevWidgets.ps1 -AndroidRoot mobile/android
Push-Location mobile/android
.\gradlew.bat assembleDebug
Pop-Location
```

Run the existing DEV workflow to start the isolated server and install its APK, only with permission. Confirm the three providers in the launcher, resize each, check light/dark themes, and tap to open Academy. Current rendering is a non-personal placeholder. No fake tasks or personal content is injected.

Existing read-only API: `GET /focus/pulse?focus=1&planner_date=YYYY-MM-DD&scope=mine`. It checks approved accounts, role, role preview and mobile environment. `WidgetSnapshot.kt` maps existing payload fields without recreating business rules. It is not wired into networking or rendering; the user session, account-switch/logout invalidation, protected storage, freshness, action/deep-link routing, work manager scheduling, selected date/team scopes and full Planner UI remain open. The app's FLAG_SECURE does not protect launcher widgets. Do not ship or expose real personal data until logout and account-switch clearing, offline expiry, and privacy are verified. No new backend API or entity is added.

Checks possible outside Android: compile `WidgetLayout.kt` and `tests/LayoutSmoke.kt` with Kotlin CLI; parse manifest/resources; `git apply --check` against target checkout. Android build and on-device test must still be run.
