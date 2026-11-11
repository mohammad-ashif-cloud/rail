import type { CapacitorConfig } from '@capacitor/cli';

/**
 * Android app (Capacitor). The web part is the bundle in mobile/ (On-board screens); the website's other sections open
 * in the in-app browser from the tab bar.
 * Build: docs/android-app.md.
 */
const config: CapacitorConfig = {
  // Changing the id after a store release makes it a different app. Confirm before publishing.
  appId: 'com.railverse.app',
  appName: 'RailVerse',
  webDir: 'mobile/dist',
  android: {
    path: 'mobile/android',
    // Required by @capacitor-community/background-geolocation: without it, updates stop after ~5 min in the background.
    useLegacyBridge: true,
  },
  plugins: {
    // API calls go through native HTTP: no CORS, and no WebView throttling in the background.
    CapacitorHttp: { enabled: true },
    // The app is always dark: light status/navigation bar icons (the default follows the phone's light/dark mode).
    SystemBars: { style: 'DARK' },
    LocalNotifications: { smallIcon: 'ic_stat_railverse', iconColor: '#4cc9f0' },
  },
};

export default config;
