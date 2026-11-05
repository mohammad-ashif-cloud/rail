'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { CircleCheck, Download } from 'lucide-react';
import type { LiveStatus, TrainStop } from '@/lib/api/types';
import { buildPack, packId } from '@/lib/onboard/pack';
import type { LngLat } from '@/lib/onboard/route';
import { getPack, savePack } from '@/lib/onboard/store';
import { formatJourneyDate } from '@/lib/journey/dates';
import { warmOfflineShell } from '@/components/pwa/ServiceWorkerRegister';

type State = { kind: 'idle' | 'saving' } | { kind: 'saved'; savedAt: string } | { kind: 'error'; message: string };

/** Saves the selected journey (route, timetable, current status) on this device for the offline On-board page. */
export function SaveOfflineButton({
  trainNumber,
  trainName,
  journeyDate,
  stops,
  track,
  live,
  timetableLabel,
  timetableCurrent,
}: {
  trainNumber: string;
  trainName: string;
  journeyDate: string;
  stops: TrainStop[];
  track: LngLat[] | null;
  live: LiveStatus | null;
  timetableLabel?: string;
  timetableCurrent?: boolean | null;
}) {
  const id = packId(trainNumber, journeyDate);
  const [state, setState] = useState<{ id: string; value: State } | null>(null);
  const current: State = state?.id === id ? state.value : { kind: 'idle' };

  useEffect(() => {
    let active = true;
    getPack(id)
      .then((pack) => {
        if (active && pack) setState({ id, value: { kind: 'saved', savedAt: pack.savedAt } });
      })
      .catch(() => undefined);
    return () => {
      active = false;
    };
  }, [id]);

  const save = async () => {
    setState({ id, value: { kind: 'saving' } });
    const pack = buildPack({ trainNumber, trainName, journeyDate, stops, track, live, timetableLabel, timetableCurrent });
    if (!pack) {
      setState({ id, value: { kind: 'error', message: 'This route has no station coordinates, so it cannot be tracked offline.' } });
      return;
    }
    try {
      await savePack(pack);
      await warmOfflineShell();
      setState({ id, value: { kind: 'saved', savedAt: pack.savedAt } });
    } catch (e) {
      setState({ id, value: { kind: 'error', message: e instanceof Error ? e.message : 'Could not save this journey.' } });
    }
  };

  return (
    <div className="rv-offline-save small">
      <div className="text-muted-rv">
        <strong className="text-body">Travelling on this train?</strong> Save the {formatJourneyDate(journeyDate)} journey on this device to follow it
        with your phone&apos;s GPS when there is no mobile data.
      </div>
      <div className="d-flex flex-wrap gap-2 align-items-center mt-2">
        <button type="button" className="btn btn-sm btn-rv-ghost" onClick={save} disabled={current.kind === 'saving'}>
          <Download size={14} aria-hidden /> {current.kind === 'saved' ? 'Update offline copy' : current.kind === 'saving' ? 'Saving…' : 'Save for offline'}
        </button>
        {current.kind === 'saved' && (
          <>
            <span className="d-inline-flex align-items-center gap-1 text-faint" role="status">
              <CircleCheck size={14} aria-hidden /> Saved on this device
            </span>
            <Link href={`/onboard#${encodeURIComponent(id)}`} className="btn btn-sm btn-rv">
              Open On-board
            </Link>
          </>
        )}
        {current.kind === 'error' && (
          <span className="text-danger" role="alert">
            {current.message}
          </span>
        )}
      </div>
    </div>
  );
}
