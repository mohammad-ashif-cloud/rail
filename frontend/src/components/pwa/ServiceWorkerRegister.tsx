'use client';

import { useEffect } from 'react';

/** Production only: in development the unhashed, hot-reloaded chunks must never be served from a cache. */
export const SW_ENABLED = process.env.NODE_ENV === 'production' || process.env.NEXT_PUBLIC_ENABLE_SW === 'true';

export function ServiceWorkerRegister() {
  useEffect(() => {
    if (!SW_ENABLED || !('serviceWorker' in navigator)) return;
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => undefined);
  }, []);
  return null;
}

/** Asks the service worker to (re)cache the on-board page and its assets. Resolves false without one. */
export async function warmOfflineShell(): Promise<boolean> {
  if (!SW_ENABLED || !('serviceWorker' in navigator)) return false;
  // `ready` never settles when registration failed, so it gets a time limit.
  const registration = await Promise.race([navigator.serviceWorker.ready, new Promise<null>((r) => setTimeout(() => r(null), 5_000))]);
  const worker = registration?.active;
  if (!worker) return false;
  return new Promise((resolve) => {
    const timeout = setTimeout(() => done(false), 20_000);
    const onMessage = (event: MessageEvent) => {
      if (event.data?.type === 'warmed') done(event.data.ok === true);
    };
    function done(ok: boolean) {
      clearTimeout(timeout);
      navigator.serviceWorker.removeEventListener('message', onMessage);
      resolve(ok);
    }
    navigator.serviceWorker.addEventListener('message', onMessage);
    worker.postMessage({ type: 'warm' });
  });
}
