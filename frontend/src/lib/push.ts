'use client';

import { api, sessionApi } from '@/lib/api/client';
import { SW_ENABLED } from '@/components/pwa/ServiceWorkerRegister';

/** Web push for journey alerts: subscription lives in the browser, the backend stores it per signed-in user. */

export type PushSupport =
  | { state: 'unsupported'; reason: string }
  | { state: 'server-disabled' }
  | { state: 'denied' }
  | { state: 'ready'; subscribed: boolean; publicKey: string };

function browserSupport(): string | null {
  if (!SW_ENABLED) return 'Notifications need the installed/production build of the site.';
  if (typeof window === 'undefined' || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    return 'This browser does not support push notifications. On iPhone, add RailVerse to the Home Screen first.';
  }
  return null;
}

async function registration(): Promise<ServiceWorkerRegistration | null> {
  const ready = navigator.serviceWorker.ready;
  return Promise.race([ready, new Promise<null>((r) => setTimeout(() => r(null), 5_000))]);
}

export async function pushSupport(): Promise<PushSupport> {
  const reason = browserSupport();
  if (reason) return { state: 'unsupported', reason };
  const config = (await api.get<{ data: { enabled: boolean; public_key: string | null } }>('/push/config')).data.data;
  if (!config.enabled || !config.public_key) return { state: 'server-disabled' };
  if (Notification.permission === 'denied') return { state: 'denied' };
  const reg = await registration();
  const subscription = await reg?.pushManager.getSubscription();
  return { state: 'ready', subscribed: !!subscription, publicKey: config.public_key };
}

export async function enablePush(publicKey: string): Promise<void> {
  if ((await Notification.requestPermission()) !== 'granted') throw new Error('Notifications were not allowed for this site.');
  const reg = await registration();
  if (!reg) throw new Error('The offline/notification worker is not running. Reload the page and try again.');
  const subscription =
    (await reg.pushManager.getSubscription()) ??
    (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: base64UrlToBytes(publicKey) }));
  const json = subscription.toJSON();
  await sessionApi.post('/me/push-subscriptions', {
    endpoint: json.endpoint,
    keys: json.keys,
    // RFC 8291 aes128gcm everywhere current; aesgcm only for old browsers that do not list it.
    content_encoding: PushManager.supportedContentEncodings?.includes('aes128gcm') === false ? 'aesgcm' : 'aes128gcm',
  });
}

export async function disablePush(): Promise<void> {
  const reg = await registration();
  const subscription = await reg?.pushManager.getSubscription();
  if (!subscription) return;
  await sessionApi.post('/me/push-subscriptions/remove', { endpoint: subscription.endpoint }).catch(() => undefined);
  await subscription.unsubscribe();
}

export async function sendTestPush(): Promise<number> {
  return (await sessionApi.post<{ data: { sent: number } }>('/me/push-subscriptions/test')).data.data.sent;
}

export function base64UrlToBytes(value: string): Uint8Array<ArrayBuffer> {
  const base64 = (value + '='.repeat((4 - (value.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(base64);
  const bytes = new Uint8Array(new ArrayBuffer(raw.length));
  for (let i = 0; i < raw.length; i++) bytes[i] = raw.charCodeAt(i);
  return bytes;
}
