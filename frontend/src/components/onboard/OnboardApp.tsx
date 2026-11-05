'use client';

import Link from 'next/link';
import { useCallback, useEffect, useMemo, useState, useSyncExternalStore } from 'react';
import { CircleAlert, LocateFixed, LocateOff, RefreshCw, Trash2, Wifi, WifiOff } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { LiveStatus } from '@/lib/api/types';
import { formatAge, formatDelay, formatLocalTime, RUNNING_STATUS_LABELS } from '@/lib/format';
import { formatJourneyDate } from '@/lib/journey/dates';
import { packModel, type JourneyPack } from '@/lib/onboard/pack';
import { minutesAtSpeed, timetablePosition, type PlacedStop, type TimetablePosition } from '@/lib/onboard/route';
import { deletePack, listPacks, savePack } from '@/lib/onboard/store';
import { Banner } from '@/components/ui/Banner';
import { DemoBadge, LocationBadge } from '@/components/ui/Badges';
import { Skeleton } from '@/components/ui/Skeleton';
import { DestinationAlarmCard } from './DestinationAlarmCard';
import { useOnboardTracking, type TrackingReading, type TrackingState } from './useOnboardTracking';

const subscribeOnline = (notify: () => void) => {
  window.addEventListener('online', notify);
  window.addEventListener('offline', notify);
  return () => {
    window.removeEventListener('online', notify);
    window.removeEventListener('offline', notify);
  };
};
const useOnline = () =>
  useSyncExternalStore(
    subscribeOnline,
    () => navigator.onLine,
    () => true,
  );

function useNow(intervalMs: number) {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = setInterval(() => setNow(Date.now()), intervalMs);
    return () => clearInterval(id);
  }, [intervalMs]);
  return now;
}

const time = (ms: number | null) => (ms === null ? '—' : formatLocalTime(new Date(ms).toISOString()));

/** Saved journeys and on-device tracking. Works offline once the page and a journey have been saved. */
export function OnboardApp() {
  const [packs, setPacks] = useState<JourneyPack[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const online = useOnline();

  useEffect(() => {
    const fromHash = () => setSelectedId(decodeURIComponent(window.location.hash.slice(1)) || null);
    fromHash();
    window.addEventListener('hashchange', fromHash);
    listPacks()
      .then(setPacks)
      .catch((e) => setError(e instanceof Error ? e.message : 'Saved journeys could not be read.'));
    return () => window.removeEventListener('hashchange', fromHash);
  }, []);

  const select = (id: string) => {
    window.history.replaceState(null, '', `#${encodeURIComponent(id)}`);
    setSelectedId(id);
  };
  const remove = async (id: string) => {
    await deletePack(id);
    setPacks((list) => list?.filter((p) => p.id !== id) ?? null);
  };
  const replace = useCallback((pack: JourneyPack) => setPacks((list) => list?.map((p) => (p.id === pack.id ? pack : p)) ?? null), []);

  const selected = packs?.find((p) => p.id === selectedId) ?? packs?.[0] ?? null;

  return (
    <>
      <div className="d-flex flex-wrap gap-2 mb-3">
        <span className="rv-chip" data-online={online}>
          {online ? <Wifi size={13} aria-hidden /> : <WifiOff size={13} aria-hidden />} {online ? 'Online' : 'Offline'}
        </span>
      </div>

      {error ? (
        <Banner tone="warn">{error}</Banner>
      ) : packs === null ? (
        <Skeleton height={120} />
      ) : packs.length === 0 ? (
        <section className="rv-card">
          <h2 className="h5">No saved journeys yet</h2>
          <p className="text-muted-rv mb-2">
            Before you board (while you still have data), open your train&apos;s page, pick the journey date and press <strong>Save for offline</strong>.
            The route and timetable are stored on this device, and this page then follows your journey with your phone&apos;s GPS, without mobile data.
          </p>
          <Link href="/trains" className="btn btn-sm btn-rv">
            Find your train
          </Link>
        </section>
      ) : (
        <div className="rv-onboard-layout">
          <aside aria-label="Saved journeys">
            <ul className="rv-onboard-packs list-unstyled mb-0">
              {packs.map((p) => (
                <li key={p.id} aria-current={p.id === selected?.id ? 'true' : undefined}>
                  <button type="button" className="rv-onboard-pack" onClick={() => select(p.id)}>
                    <span className="rv-mono text-info">{p.trainNumber}</span> {p.trainName}
                    <span className="d-block small text-faint">{formatJourneyDate(p.journeyDate)}</span>
                  </button>
                  <button type="button" className="rv-icon-btn" aria-label={`Delete saved journey ${p.trainNumber} on ${p.journeyDate}`} onClick={() => remove(p.id)}>
                    <Trash2 size={15} />
                  </button>
                </li>
              ))}
            </ul>
          </aside>
          {selected && <OnboardJourney key={selected.id} pack={selected} online={online} onUpdate={replace} />}
        </div>
      )}
    </>
  );
}

function OnboardJourney({ pack, online, onUpdate }: { pack: JourneyPack; online: boolean; onUpdate: (pack: JourneyPack) => void }) {
  // Keyed on the route parts only: refreshing the saved status or setting an alarm replaces the pack object, and a
  // new model would restart GPS tracking.
  const { line, stops, journeyDate } = pack;
  const model = useMemo(() => packModel({ line, stops, journeyDate }), [line, stops, journeyDate]);
  const tracking = useOnboardTracking(model);
  const now = useNow(15_000);
  const scheduled = useMemo(() => timetablePosition(model.stops, now), [model, now]);
  const halts = useMemo(() => model.stops.filter((s) => s.isHalt), [model]);
  const located = tracking.reading?.located?.onRoute ? tracking.reading.located : null;
  const fixTime = tracking.reading?.fix.timestamp ?? null;
  const gps = useMemo(() => (located && fixTime !== null ? { alongKm: located.alongKm, timestamp: fixTime } : null), [located, fixTime]);

  return (
    <div className="d-flex flex-column gap-3 min-w-0">
      <section className="rv-card" aria-label="Your position">
        <div className="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
          <div>
            <h2 className="h5 mb-0">
              <span className="rv-mono text-info me-2">{pack.trainNumber}</span>
              {pack.trainName}
            </h2>
            <div className="small text-faint">Journey starting {formatJourneyDate(pack.journeyDate)}</div>
          </div>
          {tracking.state === 'on' || tracking.state === 'starting' ? (
            <button type="button" className="btn btn-sm btn-rv-ghost" onClick={tracking.stop}>
              <LocateOff size={14} aria-hidden /> Stop GPS
            </button>
          ) : (
            <button type="button" className="btn btn-sm btn-rv" onClick={tracking.start}>
              <LocateFixed size={14} aria-hidden /> Track with my GPS
            </button>
          )}
        </div>

        <TrackingBody state={tracking.state} reading={tracking.reading} total={model.line.totalKm} now={now} />

        {(tracking.state === 'on' || tracking.state === 'starting') && (
          <div className="form-check form-switch small mt-3 mb-0">
            <input
              className="form-check-input"
              type="checkbox"
              role="switch"
              id="rv-wake-lock"
              checked={tracking.wakeLock}
              onChange={(e) => tracking.setWakeLock(e.target.checked)}
            />
            <label className="form-check-label text-muted-rv" htmlFor="rv-wake-lock">
              Keep the screen on while tracking (browsers pause GPS when the screen is off)
            </label>
          </div>
        )}
      </section>

      {!located && <TimetableCard position={scheduled} />}

      <DestinationAlarmCard pack={pack} halts={halts} gps={gps} now={now} trackingOn={tracking.state === 'on' || tracking.state === 'starting'} onUpdate={onUpdate} />

      <SavedStatusCard pack={pack} online={online} now={now} onUpdate={onUpdate} />

      <section className="rv-card" aria-label="Halts">
        <h2 className="h5 mb-2">Halts</h2>
        <ol className="rv-onboard-halts list-unstyled mb-0">
          {halts.map((s) => (
            <li key={s.sequence} data-state={haltState(s, located?.alongKm ?? null, located?.atHalt ?? null, scheduled)}>
              <span className="rv-onboard-dot" aria-hidden />
              <span className="flex-grow-1 min-w-0 text-truncate">
                {s.name} <span className="rv-mono text-faint small">{s.code}</span>
              </span>
              <span className="rv-mono small text-muted-rv">{time(s.arrival ?? s.departure)}</span>
            </li>
          ))}
        </ol>
        <p className="small text-faint mt-2 mb-0">
          Scheduled times from the {pack.timetableLabel ?? 'saved timetable'} (IST).{' '}
          {located ? 'Passed and next halts follow your GPS position.' : 'Without GPS, passed halts assume on-time running.'}
        </p>
      </section>
    </div>
  );
}

function TrackingBody({ state, reading, total, now }: { state: TrackingState; reading: TrackingReading | null; total: number; now: number }) {
  if (state === 'off') {
    return (
      <p className="small text-muted-rv mb-0">
        GPS works without mobile data. Your position stays on this device; it is not sent anywhere.
      </p>
    );
  }
  if (state === 'denied') return <Banner tone="warn">Location permission was refused. Allow location for this site in your browser settings to track your journey.</Banner>;
  if (state === 'unavailable') return <Banner tone="warn">This browser has no location support.</Banner>;
  if (state === 'error' && !reading) return <Banner tone="warn">No GPS signal yet. Sitting near a window helps; the timetable is shown meanwhile.</Banner>;
  if (!reading) return <div className="small text-muted-rv">Waiting for a GPS fix…</div>;

  const { fix, located, speedKmh } = reading;
  const age = Math.max(0, Math.round((now - fix.timestamp) / 1000));
  const meta = (
    <div className="small text-faint mt-2">
      <span className="rv-badge me-2" data-type="reported" title="Measured by this phone's GPS receiver, not reported by the railway or a data provider.">
        Your phone&apos;s GPS
      </span>
      ±{Math.round(fix.accuracy)} m · fix {formatAge(age)}
    </div>
  );
  if (!located) {
    return (
      <>
        <Banner tone="warn">GPS accuracy is too low (±{Math.round(fix.accuracy)} m) to place you on the route. Waiting for a better fix…</Banner>
        {meta}
      </>
    );
  }
  if (!located.onRoute) {
    return (
      <>
        <Banner tone="warn">
          You are about {Math.round(located.offRouteKm)} km from this train&apos;s route. Are you on this train? The position is not used until you are back on
          the route.
        </Banner>
        {meta}
      </>
    );
  }

  const minutes = minutesAtSpeed(located.kmToNext, speedKmh);
  const percent = total > 0 ? Math.min(100, (located.alongKm / total) * 100) : null;
  return (
    <>
      <div className="row g-3">
        <div className="col-12 col-md-6">
          <div className="rv-stat-label">{located.atHalt ? 'At' : 'Next halt'}</div>
          <div className="fs-5 fw-semibold text-truncate">{(located.atHalt ?? located.nextHalt)?.name ?? 'End of route'}</div>
          {!located.atHalt && located.nextHalt && (
            <div className="small text-muted-rv">
              {located.kmToNext !== null && `${located.kmToNext.toFixed(1)} km away · `}scheduled {time(located.nextHalt.arrival ?? located.nextHalt.departure)}
            </div>
          )}
        </div>
        <div className="col-6 col-md-3">
          <div className="rv-stat-label">Speed</div>
          <div className="fw-semibold">{speedKmh !== null ? `${Math.round(speedKmh)} km/h` : '—'}</div>
          <div className="small text-faint">measured by your phone</div>
        </div>
        <div className="col-6 col-md-3">
          <div className="rv-stat-label">At this speed</div>
          <div className="fw-semibold">{minutes !== null ? `about ${minutes} min` : '—'}</div>
          <div className="small text-faint">rough estimate</div>
        </div>
      </div>
      {located.atHalt && located.nextHalt && (
        <div className="small text-muted-rv mt-2">
          Next: {located.nextHalt.name}, {located.kmToNext?.toFixed(1)} km · scheduled {time(located.nextHalt.arrival ?? located.nextHalt.departure)}
        </div>
      )}
      {percent !== null && (
        <div className="rv-progress mt-3" role="progressbar" aria-label="Distance along the route" aria-valuenow={Math.round(percent)} aria-valuemin={0} aria-valuemax={100}>
          <span style={{ width: `${percent}%` }} />
        </div>
      )}
      {meta}
    </>
  );
}

function TimetableCard({ position }: { position: TimetablePosition }) {
  const text =
    position.state === 'not_started'
      ? `Not departed yet by the timetable${position.next ? ` (departs ${position.next.name} at ${time(position.next.departure)})` : ''}.`
      : position.state === 'at'
        ? `By the timetable the train should be at ${position.stop.name}${position.next ? `, then ${position.next.name} at ${time(position.next.arrival)}` : ''}.`
        : position.state === 'between'
          ? `By the timetable the train should be between ${position.previous.name} and ${position.next.name} (due ${time(position.next.arrival)}).`
          : 'By the timetable this journey has finished.';
  return (
    <section className="rv-card" aria-label="Timetable position">
      <div className="d-flex justify-content-between align-items-baseline gap-2 mb-1">
        <h2 className="h6 mb-0">Timetable position</h2>
        <LocationBadge type="scheduled" />
      </div>
      <p className="mb-1">{text}</p>
      <p className="small text-faint mb-0">Assumes on-time running; not a live position. Turn on GPS tracking for your actual position.</p>
    </section>
  );
}

function SavedStatusCard({ pack, online, now, onUpdate }: { pack: JourneyPack; online: boolean; now: number; onUpdate: (pack: JourneyPack) => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const status = pack.status;
  const live = status?.live;

  const refresh = async () => {
    setBusy(true);
    setError(null);
    try {
      const r = await api.get<{ data: LiveStatus }>(`/trains/${pack.trainNumber}/live`, { params: { date: pack.journeyDate } });
      if (r.data.data.journey_date !== pack.journeyDate) throw new Error('The answer was for another journey date.');
      const next: JourneyPack = { ...pack, status: { live: r.data.data, fetchedAt: new Date().toISOString() } };
      await savePack(next);
      onUpdate(next);
    } catch (e) {
      setError(describeError(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="rv-card" aria-label="Last saved railway status">
      <div className="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
        <div>
          <h2 className="h6 mb-0">Last saved railway status</h2>
          <div className="small text-faint">
            {status ? `Saved ${formatLocalTime(status.fetchedAt, true)} IST (${formatAge(Math.round((now - Date.parse(status.fetchedAt)) / 1000))})` : 'No status saved'}
          </div>
        </div>
        {online && (
          <button type="button" className="btn btn-sm btn-rv-ghost" onClick={refresh} disabled={busy}>
            <RefreshCw size={14} className={busy ? 'rv-spin' : undefined} aria-hidden /> Update now
          </button>
        )}
      </div>
      {error && (
        <p className="small text-danger d-flex align-items-center gap-1 mb-2" role="alert">
          <CircleAlert size={14} aria-hidden /> {error}
        </p>
      )}
      {live ? (
        <>
          <div className="d-flex flex-wrap gap-2 mb-2">
            <span className="rv-chip">{RUNNING_STATUS_LABELS[live.running_status]}</span>
            {live.location.type !== 'unknown' && <LocationBadge type={live.location.type} />}
            {live.provider?.is_demo && <DemoBadge />}
          </div>
          <dl className="small text-muted-rv mb-0">
            <div>
              <dt className="d-inline fw-normal text-faint">Delay: </dt>
              <dd className="d-inline">{live.provider?.is_demo ? 'Not reported' : formatDelay(live.delay_minutes)}</dd>
            </div>
            {live.last_station && (
              <div>
                <dt className="d-inline fw-normal text-faint">{live.last_station_reported ? 'Last reported: ' : 'Last point: '}</dt>
                <dd className="d-inline">{live.last_station.name}</dd>
              </div>
            )}
            <div>
              <dt className="d-inline fw-normal text-faint">Source: </dt>
              <dd className="d-inline">
                {live.provider ? live.provider.name : 'Timetable'}
                {live.last_reported_at && `, reported ${formatLocalTime(live.last_reported_at, true)} IST`}
              </dd>
            </div>
          </dl>
        </>
      ) : null}
      <p className="small text-faint mt-2 mb-0">
        {online ? 'This is a saved copy; update it while you have data.' : 'Saved before going offline, so it is not current.'}
      </p>
    </section>
  );
}

function haltState(s: PlacedStop, alongKm: number | null, atHalt: PlacedStop | null, scheduled: TimetablePosition): 'passed' | 'current' | 'upcoming' {
  if (alongKm !== null) {
    if (atHalt?.sequence === s.sequence) return 'current';
    return s.alongKm !== null && s.alongKm < alongKm ? 'passed' : 'upcoming';
  }
  if (scheduled.state === 'finished') return 'passed';
  if (scheduled.state === 'not_started') return 'upcoming';
  if (scheduled.state === 'at') return s.sequence === scheduled.stop.sequence ? 'current' : s.sequence < scheduled.stop.sequence ? 'passed' : 'upcoming';
  return s.sequence <= scheduled.previous.sequence ? 'passed' : 'upcoming';
}
