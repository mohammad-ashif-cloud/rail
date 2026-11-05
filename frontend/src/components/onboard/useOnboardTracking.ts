'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import type { PackModel } from '@/lib/onboard/pack';
import { locate, measuredSpeedKmh, type Fix, type Located } from '@/lib/onboard/route';

export type TrackingState = 'off' | 'starting' | 'on' | 'denied' | 'unavailable' | 'error';

export interface TrackingReading {
  fix: Fix;
  located: Located | null;
  speedKmh: number | null;
}

/** Fixes worse than this are shown but not used to move the position (typical in a closed AC coach). */
const MAX_USABLE_ACCURACY_M = 1500;
const HISTORY = 30;

/**
 * Follows the phone's GPS (no network needed) and places each fix on the saved route.
 * Browsers only deliver fixes while the page is visible; the screen wake lock keeps it that way while tracking.
 */
export function useOnboardTracking(model: PackModel) {
  const [state, setState] = useState<TrackingState>('off');
  const [reading, setReading] = useState<TrackingReading | null>(null);
  const [wakeLock, setWakeLock] = useState(true);
  const watchRef = useRef<number | null>(null);
  const historyRef = useRef<{ alongKm: number; timestamp: number; speed: number | null }[]>([]);

  const stop = useCallback(() => {
    if (watchRef.current !== null) navigator.geolocation.clearWatch(watchRef.current);
    watchRef.current = null;
    setState('off');
  }, []);

  const start = useCallback(() => {
    if (!('geolocation' in navigator)) {
      setState('unavailable');
      return;
    }
    if (watchRef.current !== null) return;
    setState('starting');
    watchRef.current = navigator.geolocation.watchPosition(
      (position) => {
        const fix: Fix = {
          lat: position.coords.latitude,
          lng: position.coords.longitude,
          accuracy: position.coords.accuracy,
          speed: position.coords.speed,
          timestamp: position.timestamp,
        };
        const history = historyRef.current;
        const last = history[history.length - 1];
        const located = fix.accuracy <= MAX_USABLE_ACCURACY_M ? locate(model.line, model.stops, fix, model.offRouteThresholdKm, last) : null;
        if (located?.onRoute) {
          history.push({ alongKm: located.alongKm, timestamp: fix.timestamp, speed: fix.speed });
          if (history.length > HISTORY) history.shift();
        }
        setState('on');
        setReading({ fix, located, speedKmh: located?.onRoute ? measuredSpeedKmh(history) : null });
      },
      (error) => {
        if (error.code === error.PERMISSION_DENIED) {
          stop();
          setState('denied');
        } else if (error.code === error.POSITION_UNAVAILABLE) {
          setState('error');
        }
        // TIMEOUT: keep watching; the next fix may still arrive (tunnels, cuttings).
      },
      { enableHighAccuracy: true, maximumAge: 5_000, timeout: 60_000 },
    );
  }, [model, stop]);

  // A different journey starts from scratch.
  useEffect(() => {
    historyRef.current = [];
    return () => {
      if (watchRef.current !== null) navigator.geolocation.clearWatch(watchRef.current);
      watchRef.current = null;
    };
  }, [model]);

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

  return { state, reading: state === 'off' ? null : reading, start, stop, wakeLock, setWakeLock };
}
