# Android app (Capacitor)

The Android app is the **On-board** part of RailVerse in a native shell: saved journeys, GPS tracking that keeps
running with the screen off, and the destination alarm. The rest of the site stays on the web (the app links to it).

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

## Layout

```
frontend/
  mobile/
    vite.config.ts             app bundle; aliases @ -> ../src and next/link -> a plain <a>
    (debug targets emulator/device are defined in vite.config.ts; override with RAILVERSE_API_BASE_URL)
    index.html, src/           app shell (MobileApp, AddJourney)
  src/lib/native/              platform bridges (GPS, alarm notification, cell scan); browser fallbacks included
```

## Build setup removed (2026-11-10)

The Android build setup has been removed from the repository: the native project (`frontend/mobile/android/`,
including the `CellInfo` plugin, manifest, network security config and launcher icons), `capacitor.config.ts`, the
`@capacitor/android` and `@capacitor/cli` packages, the `mobile:sync` script and the `.\rv.cmd android-apk` /
`android-install` commands (JDK 21 at `D:\jdk21`). The app code above is kept, and the web bundle still builds with
`npm run mobile:build[:emulator|:device]`. To bring the app back, restore those files from git history (the last
commit that has them is the parent of the commit that removed them) or regenerate the project with
`npx cap add android` and re-apply the customisations.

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

## Before publishing

- [ ] Confirm the application id (`com.railverse.app`); it cannot change after the first store release.
- [ ] Production API over HTTPS; release keystore and Play Console listing.
- [ ] Play policy: background location needs a prominent in-app disclosure and the Play "location permissions"
      declaration. This app uses a foreground service (visible notification) started by the user, which is the
      pattern Play expects for journey tracking; review the current policy text before submitting.
- [ ] Battery optimisation: some manufacturers stop foreground services aggressively; document the setting for
      users if testing shows it.
- [ ] RailRadar terms for storing journey data on the device (same open question as the website's offline packs).
