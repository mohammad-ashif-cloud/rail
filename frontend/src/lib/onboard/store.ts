'use client';

import type { JourneyPack } from './pack';

/** Saved journey packs in IndexedDB (per browser, never sent anywhere). */

const DB_NAME = 'railverse-onboard';
const STORE = 'packs';

function open(): Promise<IDBDatabase> {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === 'undefined') {
      reject(new Error('This browser cannot store journeys offline.'));
      return;
    }
    const request = indexedDB.open(DB_NAME, 1);
    request.onupgradeneeded = () => request.result.createObjectStore(STORE, { keyPath: 'id' });
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error('Could not open offline storage.'));
  });
}

function run<T>(mode: IDBTransactionMode, action: (store: IDBObjectStore) => IDBRequest): Promise<T> {
  return open().then(
    (db) =>
      new Promise<T>((resolve, reject) => {
        const tx = db.transaction(STORE, mode);
        const request = action(tx.objectStore(STORE));
        tx.oncomplete = () => {
          db.close();
          resolve(request.result as T);
        };
        tx.onerror = () => {
          db.close();
          reject(tx.error ?? new Error('Offline storage failed.'));
        };
      }),
  );
}

export async function listPacks(): Promise<JourneyPack[]> {
  const packs = await run<JourneyPack[]>('readonly', (s) => s.getAll());
  return packs.filter((p) => p.version === 1).sort((a, b) => a.journeyDate.localeCompare(b.journeyDate) || a.trainNumber.localeCompare(b.trainNumber));
}

export const getPack = (id: string) => run<JourneyPack | undefined>('readonly', (s) => s.get(id));

export async function savePack(pack: JourneyPack): Promise<void> {
  await run('readwrite', (s) => s.put(pack));
  // Ask the browser not to evict offline data under storage pressure (best effort; may be refused).
  await navigator.storage?.persist?.().catch(() => false);
}

export const deletePack = (id: string) => run<undefined>('readwrite', (s) => s.delete(id));
