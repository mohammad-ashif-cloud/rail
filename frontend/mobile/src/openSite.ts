import { Capacitor } from '@capacitor/core';
import { DefaultAndroidWebViewOptions, DefaultWebViewOptions, InAppBrowser, ToolbarPosition } from '@capacitor/inappbrowser';
import { APP_BROWSER_UA_TOKEN } from '@/lib/native/platform';
import { onboardHandoff, type OnboardHandoff } from './site';

let onOnboard: ((handoff: OnboardHandoff) => void) | null = null;
let listening: Promise<unknown> | null = null;

/**
 * Opens a website page in the in-app browser: a full-screen WebView over the app, with a close button back to it.
 * The app (and On-board GPS tracking) keeps running underneath. When the site navigates to its On-board page, the
 * browser closes and `handoff` receives the journey, so tracking runs in the app with the screen off.
 * Outside the Android app (Vite dev server in a browser) the page opens in a new tab.
 */
export async function openSite(url: string, siteUrl: string, handoff: (handoff: OnboardHandoff) => void): Promise<void> {
  if (!Capacitor.isNativePlatform()) {
    window.open(url, '_blank', 'noopener');
    return;
  }
  onOnboard = handoff;
  listening ??= InAppBrowser.addListener('browserPageNavigationCompleted', ({ url: loaded }) => {
    const found = onboardHandoff(loaded, siteUrl);
    if (!found) return;
    void InAppBrowser.close().catch(() => undefined);
    onOnboard?.(found);
  });
  await listening;
  await InAppBrowser.openInWebView({
    url,
    options: {
      ...DefaultWebViewOptions,
      showURL: false,
      showNavigationButtons: true,
      toolbarPosition: ToolbarPosition.TOP,
      closeButtonText: 'App',
      // The site recognises the app by this token (src/lib/native/platform.ts) and hands On-board links back.
      customWebViewUserAgent: `${navigator.userAgent} ${APP_BROWSER_UA_TOKEN}`,
      android: { ...DefaultAndroidWebViewOptions, hardwareBack: true },
    },
  });
}
