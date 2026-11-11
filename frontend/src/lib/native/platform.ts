import { Capacitor } from '@capacitor/core';

/** True inside the Android app (Capacitor); false in any browser, including the installed PWA. */
export const isNativeApp = (): boolean => Capacitor.isNativePlatform();

/**
 * Added to the user agent of the website pages the Android app opens in its in-app browser (frontend/mobile). The
 * app's own On-board screen takes over from there, see `isInAppBrowser`.
 */
export const APP_BROWSER_UA_TOKEN = 'RailVerseApp';

/** True for the website opened inside the Android app's in-app browser (not the app's own bundled screens). */
export const isInAppBrowser = (): boolean => typeof navigator !== 'undefined' && navigator.userAgent.includes(APP_BROWSER_UA_TOKEN);
