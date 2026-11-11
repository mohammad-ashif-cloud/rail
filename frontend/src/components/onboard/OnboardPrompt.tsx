'use client';

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { LocateFixed, Signal, TrainFront, X } from 'lucide-react';
import type { LiveStatus, TrainStop } from '@/lib/api/types';
import { useIsMobileDevice } from '@/lib/device';
import { isInAppBrowser } from '@/lib/native/platform';
import { buildPack, packId } from '@/lib/onboard/pack';
import type { LngLat } from '@/lib/onboard/route';
import { savePack } from '@/lib/onboard/store';
import { warmOfflineShell } from '@/components/pwa/ServiceWorkerRegister';

/** no = not on this train; network = follow the live status over mobile data; gps = On-board with the phone's GPS. */
export type OnboardChoice = 'no' | 'network' | 'gps';

const storageKey = (id: string) => `rv-onboard-choice:${id}`;
// This page view's answers, for when the browser blocks storage (private mode).
const memory = new Map<string, OnboardChoice>();
const listeners = new Set<() => void>();

function subscribeChoices(notify: () => void) {
  listeners.add(notify);
  window.addEventListener('storage', notify);
  return () => {
    listeners.delete(notify);
    window.removeEventListener('storage', notify);
  };
}

function readChoice(id: string): OnboardChoice | null {
  try {
    const v = localStorage.getItem(storageKey(id));
    return v === 'no' || v === 'network' || v === 'gps' ? v : null;
  } catch {
    return memory.get(id) ?? null;
  }
}

function writeChoice(id: string, choice: OnboardChoice) {
  try {
    localStorage.setItem(storageKey(id), choice);
  } catch {
    // Private mode or blocked storage: remembered for this page view only.
    memory.set(id, choice);
  }
  listeners.forEach((notify) => notify());
}

/**
 * "Inside this train?" for the selected journey. Asked once per journey on this device while it is running (and on
 * request for other dates). A passenger on board chooses how to follow it: the railway's live status over mobile data
 * (this page), or their own GPS on the On-board page, which works without data. Either way the journey is saved on
 * the device, so GPS stays available if the signal drops. Phones and tablets only: nobody rides a train with a desktop.
 */
export function OnboardPrompt({
  trainNumber,
  trainName,
  journeyDate,
  stops,
  track,
  live,
  usual,
  timetableLabel,
  timetableCurrent,
}: {
  trainNumber: string;
  trainName: string;
  journeyDate: string;
  stops: TrainStop[];
  track: LngLat[] | null;
  live: LiveStatus | null;
  /** Station code -> average arrival delay over recent runs. */
  usual: Map<string, number>;
  timetableLabel?: string;
  timetableCurrent?: boolean | null;
}) {
  const router = useRouter();
  const mobile = useIsMobileDevice();
  const id = packId(trainNumber, journeyDate);
  const choice = useSyncExternalStore(
    subscribeChoices,
    () => readChoice(id),
    () => null,
  );
  // Both hold the journey id they apply to, so changing the date resets them.
  const [opened, setOpened] = useState<string | null>(null);
  const [dismissed, setDismissed] = useState<string | null>(null);
  // Only a journey in progress asks by itself, and only until it is answered or closed.
  const open = mobile && (opened === id || (choice === null && live?.phase === 'current' && dismissed !== id));
  const close = useCallback(() => {
    setOpened(null);
    setDismissed(id);
  }, [id]);

  const save = useCallback(async () => {
    const pack = buildPack({ trainNumber, trainName, journeyDate, stops, track, live, usual, timetableLabel, timetableCurrent });
    if (!pack) throw new Error('This route has no station coordinates, so it cannot be followed with GPS.');
    await savePack(pack);
    return pack;
  }, [trainNumber, trainName, journeyDate, stops, track, live, usual, timetableLabel, timetableCurrent]);

  // Following over mobile data: keep the saved copy current, so GPS has the latest status if the signal drops.
  useEffect(() => {
    if (choice === 'network' && live) save().catch(() => undefined);
  }, [choice, live, save]);

  const choose = async (next: OnboardChoice) => {
    // A choice to follow the journey only counts once it is saved (a failed save keeps the dialog open).
    const pack = next === 'no' ? null : await save();
    writeChoice(id, next);
    close();
    if (!pack) return;
    // Caches the On-board page for offline use in the background (can take a while; nothing waits for it).
    void warmOfflineShell();
    if (next !== 'gps') return;
    const url = `/onboard?start=gps#${encodeURIComponent(pack.id)}`;
    // In the Android app's in-app browser a full page load hands the journey to the app (components/layout/AppHandoff).
    // eslint-disable-next-line @next/next/no-location-assign-relative-destination -- deliberate full load, see above
    if (isInAppBrowser()) window.location.assign(url);
    else router.push(url);
  };

  if (!mobile) return null;

  return (
    <>
      <div className="rv-onboard-status small d-flex flex-wrap align-items-center gap-2">
        {choice === 'network' ? (
          <>
            <span className="text-muted-rv">
              <Signal size={14} aria-hidden /> On this train · following the live status over mobile data. Saved for GPS if the signal drops.
            </span>
            <Link href={`/onboard?start=gps#${encodeURIComponent(id)}`} className="btn btn-sm btn-rv-ghost">
              <LocateFixed size={14} aria-hidden /> Switch to GPS
            </Link>
          </>
        ) : choice === 'gps' ? (
          <>
            <span className="text-muted-rv">
              <LocateFixed size={14} aria-hidden /> On this train · saved for GPS tracking without mobile data.
            </span>
            <Link href={`/onboard?start=gps#${encodeURIComponent(id)}`} className="btn btn-sm btn-rv">
              Open On-board
            </Link>
          </>
        ) : null}
        <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => setOpened(id)}>
          <TrainFront size={14} aria-hidden /> {choice === 'network' || choice === 'gps' ? 'Change' : 'On this train?'}
        </button>
      </div>
      {open && <OnboardDialog initialYes={choice === 'network' || choice === 'gps'} onChoose={choose} onClose={close} />}
    </>
  );
}

function OnboardDialog({ initialYes, onChoose, onClose }: { initialYes: boolean; onChoose: (choice: OnboardChoice) => Promise<void>; onClose: () => void }) {
  const [inside, setInside] = useState<boolean | null>(initialYes ? true : null);
  const [busy, setBusy] = useState<OnboardChoice | null>(null);
  const [error, setError] = useState<string | null>(null);
  const first = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    first.current?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  const pick = async (choice: OnboardChoice) => {
    setBusy(choice);
    setError(null);
    try {
      await onChoose(choice);
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not save this journey.');
      setBusy(null);
    }
  };

  return (
    <div className="rv-modal-backdrop" onClick={onClose}>
      <div className="rv-modal rv-card" role="dialog" aria-modal="true" aria-labelledby="rv-onboard-q" onClick={(e) => e.stopPropagation()}>
        <div className="d-flex justify-content-between align-items-start gap-2 mb-3">
          <h2 className="h5 mb-0" id="rv-onboard-q">
            Inside this train?
          </h2>
          <button type="button" className="rv-icon-btn" aria-label="Close" onClick={onClose}>
            <X size={16} />
          </button>
        </div>

        <div className="rv-toggle mb-3" role="radiogroup" aria-labelledby="rv-onboard-q">
          <button
            ref={first}
            type="button"
            role="radio"
            aria-checked={inside === true}
            onClick={() => setInside(true)}
            disabled={busy !== null}
          >
            Yes
          </button>
          <button type="button" role="radio" aria-checked={inside === false} onClick={() => void pick('no')} disabled={busy !== null}>
            No
          </button>
        </div>

        {inside && (
          <>
            <p className="small text-muted-rv mb-2">How should we follow your journey?</p>
            <div className="d-flex flex-column gap-2">
              <button type="button" className="rv-modal-option" onClick={() => void pick('network')} disabled={busy !== null}>
                <Signal size={18} aria-hidden />
                <span>
                  <span className="d-block fw-semibold">{busy === 'network' ? 'Saving…' : 'Mobile network'}</span>
                  <span className="d-block small text-muted-rv">The railway&apos;s live running status over your mobile data. This page updates every minute.</span>
                </span>
              </button>
              <button type="button" className="rv-modal-option" onClick={() => void pick('gps')} disabled={busy !== null}>
                <LocateFixed size={18} aria-hidden />
                <span>
                  <span className="d-block fw-semibold">{busy === 'gps' ? 'Saving…' : 'GPS'}</span>
                  <span className="d-block small text-muted-rv">Your phone&apos;s own GPS, no mobile data needed. Opens On-board and starts tracking.</span>
                </span>
              </button>
            </div>
            <p className="small text-faint mt-2 mb-0">Either way the journey is saved on this device, so GPS keeps working where there is no signal.</p>
          </>
        )}
        {error && (
          <p className="small text-danger mt-2 mb-0" role="alert">
            {error}
          </p>
        )}
      </div>
    </div>
  );
}
