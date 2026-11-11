'use client';

import { useEffect } from 'react';
import { isInAppBrowser } from '@/lib/native/platform';

/**
 * Inside the Android app's in-app browser, links to /onboard load as a full page instead of a client-side navigation.
 * The app only sees full page loads; it then closes the browser and opens its own On-board screen, which keeps
 * tracking with the screen off (frontend/mobile/src/openSite.ts). Does nothing in a normal browser.
 */
export function AppHandoff() {
  useEffect(() => {
    if (!isInAppBrowser()) return;
    const onClick = (event: MouseEvent) => {
      if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
      if (!(link instanceof HTMLAnchorElement)) return;
      const url = new URL(link.href);
      if (url.origin !== window.location.origin || !isOnboardPath(url.pathname)) return;
      event.preventDefault();
      window.location.assign(url.href);
    };
    // Capture phase: runs before next/link's own click handler.
    document.addEventListener('click', onClick, true);
    return () => document.removeEventListener('click', onClick, true);
  }, []);
  return null;
}

export const isOnboardPath = (pathname: string) => pathname === '/onboard' || pathname.startsWith('/onboard/');
