'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { estimateFromCells, type NetworkEstimate } from '@/lib/onboard/cells';
import type { PackModel } from '@/lib/onboard/pack';
import { locate, measuredSpeedKmh, type Fix, type Located } from '@/lib/onboard/route';
import { scanCells } from '@/lib/native/cells';
import { watchLocation, type LocationError } from '@/lib/native/location';

export type TrackingState = 'off' | 'starting' | 'on' | 'denied' | 'unavailable' | 'error';

export interface TrackingReading {
  fix: Fix;
  located: Located | null;
  speedKmh: number | null;
}

/** Fixes worse than this are shown but not used to move the position (typical in a closed AC coach). */
const MAX_USABLE_ACCURACY_M = 1500;
const HISTORY = 30;
/** Without an accurate GPS fix for this long, the mobile network estimate takes over (Android app, saved cells). */
export const GPS_GRACE_MS = 60_000;
const NETWORK_CHECK_MS = 30_000;

/**
 * Follows the phone's GPS (no network needed) and places each fix on the saved route.
 * Browsers only deliver fixes while the page is visible; the screen wake lock keeps it that way while tracking.
 * The Android app keeps receiving fixes in the background (see lib/native/location.ts).
 *
 * When GPS has had no accurate fix for a minute (silent, or too inaccurate to place), `network` holds an approximate position from the mobile network
 * cells the phone sees (lib/onboard/cells.ts). It is kept apart from `reading` on purpose: it never moves the halt
 * list, the speed, the destination alarm or the shared position, which all need GPS.
 */
export function useOnboardTracking(model: PackModel) {
  const [state, setState] = useState<TrackingState>('off');
  const [reading, setReading] = useState<TrackingReading | null>(null);
  const [wakeLock, setWakeLock] = useState(true);
  // Cleanup of the running watch; `'pending'` while the native watcher is still starting.
  const watchRef = useRef<(() => void) | 'pending' | null>(null);
  const historyRef = useRef<{ alongKm: number; timestamp: number; speed: number | null }[]>([]);
  // Tagged with the model it was made for: another journey's estimate is never shown.
  const [network, setNetwork] = useState<{ model: PackModel; estimate: NetworkEstimate | null } | null>(null);
  // Wall-clock time of the last accurate GPS fix (or of starting), for the network fallback.
  const lastGpsRef = useRef(0);

  const clear = useCallback(() => {
    if (typeof watchRef.current === 'function') watchRef.current();
    watchRef.current = null;
  }, []);

  const stop = useCallback(() => {
    clear();
    setState('off');
  }, [clear]);

  const start = useCallback(() => {
    if (watchRef.current !== null) return;
    setState('starting');
    watchRef.current = 'pending';
    lastGpsRef.current = Date.now();
    setNetwork(null);
    const onFix = (fix: Fix) => {
      const history = historyRef.current;
      const last = history[history.length - 1];
      const located = fix.accuracy <= MAX_USABLE_ACCURACY_M ? locate(model.line, model.stops, fix, model.offRouteThresholdKm, last) : null;
      // Any accurate fix counts, on the route or not: an accurate fix away from the route says "not on this train",
      // which a cell match must not overrule.
      if (located) {
        lastGpsRef.current = Date.now();
        setNetwork(null);
      }
      if (located?.onRoute) {
        history.push({ alongKm: located.alongKm, timestamp: fix.timestamp, speed: fix.speed });
        if (history.length > HISTORY) history.shift();
      }
      setState('on');
      setReading({ fix, located, speedKmh: located?.onRoute ? measuredSpeedKmh(history) : null });
    };
    const onError = (error: LocationError) => {
      if (error === 'denied' || error === 'unavailable') {
        clear();
        setState(error);
      } else {
        setState('error');
      }
    };
    watchLocation(onFix, onError).then(
      (cleanup) => {
        // Stopped (or unmounted) while the watcher was starting.
        if (watchRef.current === 'pending') watchRef.current = cleanup;
        else cleanup();
      },
      () => {
        watchRef.current = null;
        setState('error');
      },
    );
  }, [model, clear]);

  // Mobile network fallback while GPS is silent or unusable.
  const tracking = state === 'on' || state === 'starting' || state === 'error';
  useEffect(() => {
    if (!tracking || model.cells.size === 0) return;
    let active = true;
    const check = () => {
      if (Date.now() - lastGpsRef.current < GPS_GRACE_MS) return;
      void scanCells().then((seen) => {
        // GPS may have come back while scanning; it always wins.
        if (active && Date.now() - lastGpsRef.current >= GPS_GRACE_MS) setNetwork({ model, estimate: estimateFromCells(model.cells, model.stops, seen, Date.now()) });
      });
    };
    const timer = setInterval(check, NETWORK_CHECK_MS);
    // First look right after the grace period rather than up to 30 s later.
    const first = setTimeout(check, Math.max(0, GPS_GRACE_MS - (Date.now() - lastGpsRef.current)) + 100);
    return () => {
      active = false;
      clearInterval(timer);
      clearTimeout(first);
    };
  }, [tracking, model]);

  // A different journey starts from scratch.
  useEffect(() => {
    historyRef.current = [];
    return clear;
  }, [model, clear]);

  // Screen wake lock while tracking; browsers release it when the page is hidden, so it is re-acquired on return.
  useEffect(() => {
    if (state !== 'on' || !wakeLock || !('wakeLock' in navigator)) return;
    let sentinel: WakeLockSentinel | null = null;
    let active = true;
    const acquire = () => {
      if (document.visibilityState !== 'visible') return;
      navigator.wakeLock
        .request('screen')
        .then((s) => {
          if (active) sentinel = s;
          else void s.release();
        })
        .catch(() => undefined);
    };
    acquire();
    document.addEventListener('visibilitychange', acquire);
    return () => {
      active = false;
      document.removeEventListener('visibilitychange', acquire);
      void sentinel?.release().catch(() => undefined);
    };
  }, [state, wakeLock]);

  return { state, reading: state === 'off' ? null : reading, network: state !== 'off' && network?.model === model ? network.estimate : null, start, stop, wakeLock, setWakeLock };
}
