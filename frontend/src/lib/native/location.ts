'use client';

import { registerPlugin } from '@capacitor/core';
import type { BackgroundGeolocationPlugin } from '@capacitor-community/background-geolocation';
import type { Fix } from '@/lib/onboard/route';
import { requestNotificationPermission } from './notify';
import { isNativeApp } from './platform';

/**
 * Phone GPS for on-board tracking. In a browser: the Geolocation API (only while the page is visible).
 * In the Android app: a foreground location service, so tracking continues with the screen off; Android shows a
 * persistent notification while it runs.
 */

export type LocationError = 'denied' | 'unavailable' | 'no-signal';

const BackgroundGeolocation = registerPlugin<BackgroundGeolocationPlugin>('BackgroundGeolocation');

export async function watchLocation(onFix: (fix: Fix) => void, onError: (error: LocationError) => void): Promise<() => void> {
  if (isNativeApp()) {
    // First, so the tracking notification is visible from the start (Android 13+ hides it without the permission).
    await requestNotificationPermission();
    const id = await BackgroundGeolocation.addWatcher(
      {
        backgroundTitle: 'RailVerse is following your journey',
        backgroundMessage: "Using your phone's GPS for your saved journey. Stop tracking in the app to end this.",
        requestPermissions: true,
        stale: false,
        distanceFilter: 0,
      },
      (location, error) => {
        if (error) {
          onError(error.code === 'NOT_AUTHORIZED' ? 'denied' : 'no-signal');
          return;
        }
        if (!location) return;
        onFix({
          lat: location.latitude,
          lng: location.longitude,
          accuracy: location.accuracy,
          speed: location.speed,
          timestamp: location.time ?? Date.now(),
          simulated: location.simulated,
        });
      },
    );
    return () => void BackgroundGeolocation.removeWatcher({ id });
  }

  if (!('geolocation' in navigator)) {
    onError('unavailable');
    return () => undefined;
  }
  const id = navigator.geolocation.watchPosition(
    (position) =>
      onFix({
        lat: position.coords.latitude,
        lng: position.coords.longitude,
        accuracy: position.coords.accuracy,
        speed: position.coords.speed,
        timestamp: position.timestamp,
      }),
    (error) => {
      if (error.code === error.PERMISSION_DENIED) onError('denied');
      else if (error.code === error.POSITION_UNAVAILABLE) onError('no-signal');
      // TIMEOUT: keep watching; the next fix may still arrive (tunnels, cuttings).
    },
    { enableHighAccuracy: true, maximumAge: 5_000, timeout: 60_000 },
  );
  return () => navigator.geolocation.clearWatch(id);
}

/**
 * One position for a lookup (e.g. stations near me), then location is released: no tracking. In the app, a
 * foreground-only watcher (no `backgroundMessage`: no location service, no notification) that waits for a
 * fresh fix (a last-known one can be hours old and far away). Rejects with a `LocationError`.
 */
export function currentPosition(timeoutMs = 20_000): Promise<{ lat: number; lng: number }> {
  if (isNativeApp()) {
    return new Promise((resolve, reject) => {
      let id: string | null = null;
      let done = false;
      const finish = (result: { lat: number; lng: number } | LocationError) => {
        if (done) return;
        done = true;
        clearTimeout(timer);
        if (id) void BackgroundGeolocation.removeWatcher({ id });
        if (typeof result === 'string') reject(result);
        else resolve(result);
      };
      const timer = setTimeout(() => finish('no-signal'), timeoutMs);
      BackgroundGeolocation.addWatcher({ requestPermissions: true, stale: false, distanceFilter: 0 }, (location, error) => {
        if (error) finish(error.code === 'NOT_AUTHORIZED' ? 'denied' : 'no-signal');
        else if (location) finish({ lat: location.latitude, lng: location.longitude });
      })
        .then((watcherId) => {
          id = watcherId;
          if (done) void BackgroundGeolocation.removeWatcher({ id: watcherId });
        })
        .catch(() => finish('unavailable'));
    });
  }

  if (!('geolocation' in navigator)) return Promise.reject<{ lat: number; lng: number }>('unavailable');
  return new Promise((resolve, reject) =>
    navigator.geolocation.getCurrentPosition(
      (position) => resolve({ lat: position.coords.latitude, lng: position.coords.longitude }),
      (error) => reject(error.code === error.PERMISSION_DENIED ? 'denied' : 'no-signal'),
      { enableHighAccuracy: false, timeout: timeoutMs, maximumAge: 5 * 60_000 },
    ),
  );
}

/** Opens the app's system settings (native only), for a refused location permission. */
export function openLocationSettings(): void {
  if (isNativeApp()) void BackgroundGeolocation.openSettings();
}
