# Android app (Capacitor)

The Android app is the **On-board** part of RailVerse in a native shell: saved journeys, GPS tracking that keeps
running with the screen off, and the destination alarm. The app opens on a Home screen (trains between stations, a
train, a station's departure board, recent searches); a bottom tab bar (Home, Radar, PNR, On-board) switches screens,
and search results, Radar and PNR open the website inside the app (see "Website tabs" below).

## Why the screens are bundled, not loaded from the site

Capacitor can point the WebView at a remote URL (`server.url`), but that mode is meant for live reload, and on
Android a service worker intercepting requests stops Capacitor's native-plugin bridge from being injected. So the
app ships its own small web bundle (`frontend/mobile/`, built with Vite) inside the APK. It works offline by
construction; no service worker is used in the app.

The bundle reuses the website code: `components/onboard/*` and `lib/onboard/*` (route maths, journey packs in
IndexedDB, alarm). Platform differences live in `lib/native/`:

| | Website / PWA | Android app |
|---|---|---|
| GPS (`lib/native/location.ts`) | Geolocation API, only while the page is visible (screen wake lock) | `@capacitor-community/background-geolocation`: foreground location service, continues with the screen off; Android shows a "RailVerse is following your journey" notification |
| Alarm notification (`lib/native/notify.ts`) | Service worker notification | `@capacitor/local-notifications`, high-importance channel "Destination alarm" (sound, vibration, lock screen) |
| Saving a journey | "Save for offline" on the train page | "Add a journey" form (train number + date), `lib/onboard/download.ts` |
| API calls | Browser `fetch`/XHR (CORS) | `CapacitorHttp` (native HTTP: no CORS, not throttled in the background) |

Data rules are the same as on the website: the phone's position is labelled "Your phone's GPS", estimates are
labelled, and the timetable fallback is labelled as timetable.

## Home screen

`mobile/src/Home.tsx`, bundled like On-board. From/To stations (with swap) open `/routes?from=…&to=…`; the train
field opens `/trains/<number>` (or `/trains?q=…`); the departure board field opens `/stations/<code>` (or
`/stations?q=…`). Suggestions come from the API (`/stations/search`, `/trains/search`) and need a connection. Home
and On-board stay mounted when switching tabs, so GPS tracking is never interrupted.

- **Search history:** the last 5 trains opened (number, name, origin - destination), newest first. A number typed
  without picking a suggestion is looked up (`/trains/{number}`) for its name and route.
- **Station fields** (From, To, departure board), tapped empty: the last 5 stations picked ("Recent") and "Near you":
  up to 5 passenger stations within 25 km (`GET /api/v1/stations/nearby`, stations where at least one train halts),
  with the straight-line distance to the station's dataset coordinates. The position is requested only after a tap
  on "Show stations near me" (or automatically once location access was granted), is one fresh fix (no tracking, no
  notification; `currentPosition` in `src/lib/native/location.ts`), and is rounded to 3 decimals (about 100 m)
  before it is sent. The server uses it for that query only and answers `Cache-Control: private, no-store`.
- History is kept in this phone's `localStorage` only (`mobile/src/recent.ts`).

On phones the website's train page uses the On-board look: the Stations card lists halts, each with a collapsible
"N stations without stop" group (the group holding the last reported point or the station selected on the map opens
by itself), and the section cards collapse from their title (Journey status, Route and Stations start open; the others
start collapsed). Larger screens keep the full timetable and always-open cards.

## Website tabs (in-app browser)

Search results and the Radar and PNR tabs open the live website with `@capacitor/inappbrowser` (`openInWebView`): a
full-screen WebView over the app with an "App" button and back/forward arrows. The bundled On-board screen keeps running
underneath, so GPS tracking is not interrupted. The website needs a connection; offline, the tabs say so instead.

- The in-app browser has its own storage (separate process, `isIsolated`), so journeys saved on the website are not
  the app's journeys.
- Handoff: the browser's user agent ends in `RailVerseApp` (`APP_BROWSER_UA_TOKEN`, `src/lib/native/platform.ts`).
  On that user agent the site loads `/onboard` links as full pages (`components/layout/AppHandoff.tsx`, and "Switch
  to GPS" in `OnboardPrompt`); the app only sees full page loads (`browserPageNavigationCompleted`). It then closes the
  browser, downloads the journey from the `#<train>:<date>` link into its own storage if needed and opens it, starting
  GPS when the link has `?start=gps` (`mobile/src/MobileApp.tsx`, `mobile/src/openSite.ts`).
- Development: `next.config.ts` allows `10.0.2.2` in `allowedDevOrigins`, otherwise `next dev` refuses the emulator's
  hot-reload socket and the pages never hydrate (menus and buttons do nothing). `android-install device` forwards
  port 3000 as well as 8080.
- `@capacitor/inappbrowser` needs Android 8.0: `minSdkVersion` is 26.

## Layout

```
frontend/
  mobile/
    vite.config.ts             app bundle; aliases @ -> ../src and next/link -> a plain <a>
    (debug targets emulator/device are defined in vite.config.ts; override with RAILVERSE_API_BASE_URL)
    index.html, src/           app shell (MobileApp, AddJourney)
  src/lib/native/              platform bridges (GPS, alarm notification, cell scan); browser fallbacks included
```

## Build setup (regenerated 2026-11-10)

The native project was regenerated with `npx cap add android` (Capacitor 8.6) and upgraded past the Capacitor
template's defaults:

| Tool | Version | Note |
|---|---|---|
| JDK | 25 (Android Studio's bundled `jbr`) | no separate JDK install; override with `RAILVERSE_JAVA_HOME` |
| Gradle wrapper | 9.9.0 | the template's 8.14.3 cannot run on Java 25 |
| Android Gradle Plugin | 9.5.1 | the template ships 8.13 |
| compileSdk / targetSdk | 37 / 36 | targetSdk 37 opts into Android 17 behaviour changes: test before raising it |
| JDK 21 toolchain | auto-downloaded to `~/.gradle/jdks` | `@capacitor/local-notifications` pins `jvmToolchain(21)`; the foojay resolver in `settings.gradle` provisions it |

`@capacitor-community/background-geolocation` 1.3.1 was written for AGP 8.0: `scripts/patch-android-plugins.mjs`
(run by `npm run mobile:sync`) rewrites the ProGuard line AGP 9 rejects. Drop the patch when the plugin is updated.

App-specific files re-applied on top of the template: `AndroidManifest.xml` (network security config,
`SCHEDULE_EXACT_ALARM` removed), `MainActivity` + `CellInfoPlugin`, the debug/release network security configs,
launcher and notification icons, and the background-geolocation notification strings.

Requirements: Android Studio (SDK platform 37, build tools; the first Gradle run downloads the rest).

```powershell
.\rv.cmd android-apk                # debug APK against the emulator backend (10.0.2.2:8080)
.\rv.cmd android-install device     # build, install and open on a USB phone (adb reverse tcp:8080)
```

Manually: `npm run mobile:build:emulator; npm run mobile:sync` in `frontend/`, then `gradlew assembleDebug` in
`frontend/mobile/android` with `JAVA_HOME` set to `C:\Program Files\Android\Android Studio\jbr`, or open the folder
in Android Studio (`npx cap open android`).

## Verified on the emulator (2026-11-05, Android 14, train 12488)

- Add a journey (237 route points, 21 halts, RailRadar track geometry), GPS at Mitawali: "Next halt Tundla Jn
  10.5 km", "Passing Mitawali MTI (no stop)"; the "Show N stations passed without stopping" toggle.
- Foreground service notification while tracking; fixes keep arriving with the screen off; removed on Stop GPS.
- Destination alarm with the screen off: "Approaching Tundla Jn" on the high-importance channel. Notifications are
  posted with `isExactNotification: false`: with the default (exact) the plugin first opens the "Alarms &
  reminders" settings screen, which never appears with the screen off, and the call hung. `SCHEDULE_EXACT_ALARM` is
  removed from the manifest (`tools:node="remove"`).
- Cold start in airplane mode: saved journeys and GPS tracking work. The emulator keeps reporting its virtual network
  as connected in airplane mode, so the Online/Offline chip stays "Online" there (the WebView follows Android's
  connectivity state; a real phone in airplane mode reports offline).
- Debug builds log every plugin result to logcat (`Capacitor/Console`); release builds do not.

## Verified on the emulator (2026-11-10, Android 17, large phone 1344x2992, regenerated build)

- Same flow as below with train 12488: add a journey, GPS at Mitawali ("Next halt Tundla Jn 10.5 km", "Passing
  Mitawali MTI (no stop)"), destination alarm with the screen off ("Approaching Tundla Jn", 4.7 km, importance 5).
- Background GPS: with the app in the background (Settings in front) and with the screen off, fixes kept arriving
  (about one per second) and the position advanced along the line; on return the app showed the new position.
- "Track with my GPS" now asks for the notification permission first (Android 13+): without it the "following your
  journey" notification of the location service was hidden when tracking started before an alarm was set.
- The status bar uses light icons (`SystemBars.style: 'DARK'`) and an opaque strip covers the transparent bar, so
  scrolled content no longer shows under the clock.
- Re-launching the app while `installDebug` replaces the APK can leave it on the splash screen; force-stop and
  open it again.

## Verified on the emulator (2026-11-11, Android 17, website tabs)

- Tab bar on the On-board screen; Trains opens `/trains` in the in-app browser (site hydrated, menu works).
- Site menu → On-board closes the browser and shows the app's On-board screen.
- A `/onboard#12488:2026-11-11` link downloads that journey into the app and opens it (timetable position labelled
  "Timetable").

## Before publishing

- [ ] Confirm the application id (`com.railverse.app`); it cannot change after the first store release.
- [ ] Production API over HTTPS; release keystore and Play Console listing.
- [ ] Play policy: background location needs a prominent in-app disclosure and the Play "location permissions"
      declaration. This app uses a foreground service (visible notification) started by the user, which is the
      pattern Play expects for journey tracking; review the current policy text before submitting.
- [ ] Battery optimisation: some manufacturers stop foreground services aggressively; document the setting for
      users if testing shows it.
- [ ] RailRadar terms for storing journey data on the device (same open question as the website's offline packs).
