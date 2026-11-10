'use client';

import { LocalNotifications } from '@capacitor/local-notifications';
import { isNativeApp } from './platform';

/**
 * System notification for the destination alarm. Native: a high-importance channel with sound and vibration, which
 * Android shows over other apps and on the lock screen. Browser: through the service worker when there is one.
 */

const ALARM_CHANNEL = 'destination-alarm';
let channelReady: Promise<void> | null = null;

function ensureChannel(): Promise<void> {
  channelReady ??= LocalNotifications.createChannel({
    id: ALARM_CHANNEL,
    name: 'Destination alarm',
    description: 'Rings before your stop',
    importance: 5,
    visibility: 1,
    vibration: true,
  }).catch(() => undefined);
  return channelReady;
}

/**
 * Native only: asks for Android's notification permission (13+). Without it the GPS service's "following your
 * journey" notification is hidden, so this is also asked when tracking starts, not only when the alarm is set.
 * A refusal is not an error: tracking still runs.
 */
export async function requestNotificationPermission(): Promise<void> {
  if (!isNativeApp()) return;
  const { display } = await LocalNotifications.checkPermissions().catch(() => ({ display: 'denied' as const }));
  if (display !== 'granted') await LocalNotifications.requestPermissions().catch(() => undefined);
}

/** Asks for notification permission (call from a user action, e.g. when the alarm is set). */
export async function requestAlarmPermission(): Promise<void> {
  if (isNativeApp()) {
    await requestNotificationPermission();
    await ensureChannel();
  } else if ('Notification' in window && Notification.permission === 'default') {
    await Notification.requestPermission().catch(() => undefined);
  }
}

export async function showAlarmNotification(title: string, body: string, url: string): Promise<void> {
  if (isNativeApp()) {
    try {
      await ensureChannel();
      // Shown immediately, so not an "exact alarm": with the default (exact) and no exact-alarm permission the plugin
      // opens the "Alarms & reminders" settings screen first, which never appears with the screen off, and the call
      // hangs. The time limit keeps any such hang from blocking the caller.
      await Promise.race([
        LocalNotifications.schedule({
          notifications: [{ id: 1, title, body, channelId: ALARM_CHANNEL, isExactNotification: false, autoCancel: true, extra: { url } }],
        }),
        new Promise((resolve) => setTimeout(resolve, 5_000)),
      ]);
    } catch {
      // The in-app alarm still rings.
    }
    return;
  }
  if (!('Notification' in window) || Notification.permission !== 'granted') return;
  const options: NotificationOptions = { body, tag: 'destination-alarm', icon: '/icons/icon-192.png', requireInteraction: true, data: { url } };
  try {
    const registration = await Promise.race([navigator.serviceWorker?.ready, new Promise<null>((r) => setTimeout(() => r(null), 2_000))]);
    if (registration) await registration.showNotification(title, options);
    else new Notification(title, options);
  } catch {
    // The in-page alarm still rings.
  }
}
