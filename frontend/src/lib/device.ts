'use client';

import { useSyncExternalStore } from 'react';
import { isNativeApp } from '@/lib/native/platform';

/** Phone or tablet: the Android app, a mobile browser, or an iPad (which reports itself as a Mac with touch). */
export function isMobileDevice(): boolean {
  if (typeof navigator === 'undefined') return false;
  const ua = navigator.userAgent;
  const hints = (navigator as Navigator & { userAgentData?: { mobile?: boolean } }).userAgentData;
  return isNativeApp() || hints?.mobile === true || /Android|iPhone|iPad|iPod|Mobi/i.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
}

const noSubscription = () => () => undefined;

/** False on the server and during hydration, then the device's answer. */
export const useIsMobileDevice = () => useSyncExternalStore(noSubscription, isMobileDevice, () => false);

/** Bootstrap's `md` breakpoint: below it the layout is the phone layout. */
const PHONE_QUERY = '(max-width: 767.98px)';

function subscribePhoneWidth(onChange: () => void) {
  if (typeof window === 'undefined' || !window.matchMedia) return () => undefined;
  const query = window.matchMedia(PHONE_QUERY);
  query.addEventListener('change', onChange);
  return () => query.removeEventListener('change', onChange);
}

/** Phone-width viewport. False on the server and during hydration (the desktop layout), then the viewport's answer. */
export const useIsPhoneWidth = () =>
  useSyncExternalStore(subscribePhoneWidth, () => typeof window !== 'undefined' && !!window.matchMedia?.(PHONE_QUERY).matches, () => false);
