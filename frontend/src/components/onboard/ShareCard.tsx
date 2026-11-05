'use client';

import { useEffect, useRef, useState } from 'react';
import { Users } from 'lucide-react';
import { describeError } from '@/lib/api/errors';
import { formatLocalTime } from '@/lib/format';
import { scanCells } from '@/lib/native/cells';
import type { JourneyPack } from '@/lib/onboard/pack';
import { newShareToken, sendSample, SHARE_INTERVAL_MS, SHARE_REASONS } from '@/lib/onboard/share';
import { savePack } from '@/lib/onboard/store';
import type { TrackingReading } from './useOnboardTracking';

type LastSend = { at: number; text: string; ok: boolean };

/**
 * Opt-in: share this phone's position so other passengers see where the train is. Off by default, per journey,
 * and only while GPS tracking runs and there is a connection. Nothing is queued offline (an old position is useless).
 */
export function ShareCard({
  pack,
  reading,
  trackingOn,
  online,
  onUpdate,
}: {
  pack: JourneyPack;
  reading: TrackingReading | null;
  trackingOn: boolean;
  online: boolean;
  onUpdate: (pack: JourneyPack) => void;
}) {
  const enabled = pack.share?.enabled === true;
  const [last, setLast] = useState<LastSend | null>(null);
  const lastSentFix = useRef(Number.NEGATIVE_INFINITY);
  const inFlight = useRef(false);

  const toggle = (on: boolean) => {
    // A new token each time sharing is turned on: earlier points cannot be linked to later ones.
    const next: JourneyPack = { ...pack, share: on ? { enabled: true, token: newShareToken() } : null };
    onUpdate(next);
    void savePack(next).catch(() => undefined);
  };

  useEffect(() => {
    const token = pack.share?.enabled ? pack.share.token : null;
    const fix = reading?.fix;
    if (!token || !fix || !trackingOn || !online || inFlight.current) return;
    if (!reading?.located?.onRoute) return;
    if (fix.timestamp - lastSentFix.current < SHARE_INTERVAL_MS) return;
    inFlight.current = true;
    lastSentFix.current = fix.timestamp;
    scanCells()
      .then((cells) => sendSample(pack.trainNumber, pack.journeyDate, token, fix, cells))
      .then((r) => setLast({ at: Date.now(), ok: r.accepted, text: r.accepted ? 'Shared' : (SHARE_REASONS[r.reason ?? ''] ?? 'Not used.') }))
      .catch((e) => setLast({ at: Date.now(), ok: false, text: `Not sent: ${describeError(e)}` }))
      .finally(() => {
        inFlight.current = false;
      });
  }, [pack.share, pack.trainNumber, pack.journeyDate, reading, trackingOn, online]);

  return (
    <section className="rv-card" aria-label="Share the train's position">
      <div className="form-check form-switch mb-2">
        <input className="form-check-input" type="checkbox" role="switch" id="rv-share" checked={enabled} onChange={(e) => toggle(e.target.checked)} />
        <label className="form-check-label fw-semibold d-inline-flex align-items-center gap-2" htmlFor="rv-share">
          <Users size={16} aria-hidden /> Share this train&apos;s position with other passengers
        </label>
      </div>
      <p className="small text-muted-rv mb-2">
        While GPS tracking is on and you have a connection, your phone sends its position about every 30 seconds so others can see where this train is.
      </p>
      <ul className="small text-faint ps-3 mb-2">
        <li>Sent: GPS position, accuracy, speed and time, with the train number and date. In the app, also the IDs of the mobile network towers your phone sees, so we learn where they cover the line.</li>
        <li>Not sent: your name, account, contacts or anything else on your phone. A random code identifies this journey only.</li>
        <li>Your points are deleted after an hour. Others see only the train&apos;s position, never your own track.</li>
      </ul>
      {enabled && (
        <p className="small mb-0" role="status">
          {!trackingOn
            ? 'Turn on "Track with my GPS" to start sharing.'
            : !online
              ? 'Offline: nothing is sent until you have a connection again.'
              : last
                ? `${last.text} (${formatLocalTime(new Date(last.at).toISOString())})`
                : 'Waiting for a GPS position on the route…'}
        </p>
      )}
    </section>
  );
}
