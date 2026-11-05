import { Capacitor } from '@capacitor/core';

/** True inside the Android app (Capacitor); false in any browser, including the installed PWA. */
export const isNativeApp = (): boolean => Capacitor.isNativePlatform();
