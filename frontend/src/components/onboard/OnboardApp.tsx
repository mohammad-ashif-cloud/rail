'use client';

import Link from 'next/link';
import { Fragment, useCallback, useEffect, useMemo, useState, useSyncExternalStore, type ReactNode } from 'react';
import { ChevronDown, ChevronRight, CircleAlert, LocateFixed, LocateOff, RefreshCw, Trash2, Wifi, WifiOff } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { LiveStatus } from '@/lib/api/types';
import { formatAge, formatDelay, formatLocalTime, RUNNING_STATUS_LABELS } from '@/lib/format';
import { formatJourneyDate } from '@/lib/journey/dates';
import { expectedArrival, reportedDelay, type Delay } from '@/lib/journey/eta';
import type { NetworkEstimate } from '@/lib/onboard/cells';
import { packModel, type JourneyPack } from '@/lib/onboard/pack';
import { gpsDelayMinutes, minutesAtSpeed, passingPoint, timetablePosition, type Located, type PlacedStop, type TimetablePosition } from '@/lib/onboard/route';
import { deletePack, listPacks, savePack } from '@/lib/onboard/store';
import { Banner } from '@/components/ui/Banner';
import { DemoBadge, LocationBadge } from '@/components/ui/Badges';
import { Skeleton } from '@/components/ui/Skeleton';
import { isNativeApp } from '@/lib/native/platform';
import { DestinationAlarmCard } from './DestinationAlarmCard';
import { ShareCard } from './ShareCard';
import { Speedometer } from './Speedometer';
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

/** Scheduled arrival at a halt shifted by the current delay estimate, else by its usual delay (null = no change). */
function haltEta(s: PlacedStop, delay: Delay | null, usual: Map<string, number>) {
  const at = s.arrival ?? s.departure;
  return at === null ? null : expectedArrival(new Date(at).toISOString(), s.code, delay?.minutes ?? null, usual);
}

const delayNote = (delay: Delay, reportedAt: string | null) =>
  delay.basis === 'gps'
    ? `${formatDelay(delay.minutes)} by your GPS against the timetable`
    : `if the ${formatDelay(delay.minutes)} reported${reportedAt ? ` at ${formatLocalTime(reportedAt)}` : ''} holds`;

/**
 * Saved journeys and on-device tracking. Works offline once the page and a journey have been saved.
 * `addJourney` (Android app) renders a form for downloading a journey here; the website saves journeys from the
 * train page instead.
 */
export function OnboardApp({ addJourney }: { addJourney?: (onAdded: (pack: JourneyPack) => void) => ReactNode } = {}) {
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
  const added = useCallback((pack: JourneyPack) => {
    setPacks((list) => [...(list ?? []).filter((p) => p.id !== pack.id), pack].sort((a, b) => a.journeyDate.localeCompare(b.journeyDate) || a.trainNumber.localeCompare(b.trainNumber)));
    window.history.replaceState(null, '', `#${encodeURIComponent(pack.id)}`);
    setSelectedId(pack.id);
  }, []);
  const replace = useCallback((pack: JourneyPack) => setPacks((list) => list?.map((p) => (p.id === pack.id ? pack : p)) ?? null), []);

  const selected = packs?.find((p) => p.id === selectedId) ?? packs?.[0] ?? null;

  return (
    <>
      <div className="d-flex flex-wrap gap-2 mb-3">
        <span className="rv-chip" data-online={online}>
          {online ? <Wifi size={13} aria-hidden /> : <WifiOff size={13} aria-hidden />} {online ? 'Online' : 'Offline'}
        </span>
      </div>

      {addJourney?.(added)}

      {error ? (
        <Banner tone="warn">{error}</Banner>
      ) : packs === null ? (
        <Skeleton height={120} />
      ) : packs.length === 0 ? (
        <section className="rv-card">
          <h2 className="h5">No saved journeys yet</h2>
          {addJourney ? (
            <p className="text-muted-rv mb-0">
              Before you board (while you still have data), add your train and journey date above. The route and timetable are stored on this
              phone, and the app then follows your journey with your phone&apos;s GPS, without mobile data.
            </p>
          ) : (
            <>
              <p className="text-muted-rv mb-2">
                Before you board (while you still have data), open your train&apos;s page, pick the journey date, press <strong>On this train?</strong> and
                answer <strong>Yes</strong>.
                The route and timetable are stored on this device, and this page then follows your journey with your phone&apos;s GPS, without mobile data.
              </p>
              <Link href="/trains" className="btn btn-sm btn-rv">
                Find your train
              </Link>
            </>
          )}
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
  const { line, stops, journeyDate, cells } = pack;
  const model = useMemo(() => packModel({ line, stops, journeyDate, cells }), [line, stops, journeyDate, cells]);
  const tracking = useOnboardTracking(model);
  const now = useNow(15_000);
  const scheduled = useMemo(() => timetablePosition(model.stops, now), [model, now]);
  const halts = useMemo(() => model.stops.filter((s) => s.isHalt), [model]);
  const located = tracking.reading?.located?.onRoute ? tracking.reading.located : null;
  const fixTime = tracking.reading?.fix.timestamp ?? null;
  const gps = useMemo(() => (located && fixTime !== null ? { alongKm: located.alongKm, timestamp: fixTime } : null), [located, fixTime]);
  // Current delay: measured from this phone's GPS when it has a position, else the last delay the railway reported.
  const gpsDelay = gps ? gpsDelayMinutes(model.stops, gps.alongKm, gps.timestamp) : null;
  const savedDelay = reportedDelay(pack.status?.live ?? null);
  const delay: Delay | null = gpsDelay !== null ? { minutes: gpsDelay, basis: 'gps' } : savedDelay !== null ? { minutes: savedDelay, basis: 'reported' } : null;
  const reportedAt = pack.status?.live.last_reported_at ?? null;
  const usual = useMemo(() => new Map(Object.entries(pack.usual ?? {})), [pack.usual]);

  // Opened from the train page's "Inside this train?" with GPS chosen: start tracking right away. The request leaves
  // the URL only once tracking has started (React's development double mount stops the first watch and starts again).
  const { start, state: trackingState } = tracking;
  useEffect(() => {
    const url = new URL(window.location.href);
    if (url.searchParams.get('start') !== 'gps' || decodeURIComponent(url.hash.slice(1)) !== pack.id) return;
    if (trackingState === 'off') {
      start();
      return;
    }
    url.searchParams.delete('start');
    window.history.replaceState(null, '', url);
  }, [start, trackingState, pack.id]);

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

        <TrackingBody
          state={tracking.state}
          reading={tracking.reading}
          network={tracking.network}
          total={model.line.totalKm}
          stops={model.stops}
          now={now}
          sharing={pack.share?.enabled === true}
          delay={delay}
          reportedAt={reportedAt}
          usual={usual}
        />

        {(tracking.state === 'on' || tracking.state === 'starting') && !isNativeApp() && (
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

      <ShareCard pack={pack} reading={tracking.reading} trackingOn={tracking.state === 'on'} online={online} onUpdate={onUpdate} />

      <DestinationAlarmCard pack={pack} halts={halts} gps={gps} now={now} trackingOn={tracking.state === 'on' || tracking.state === 'starting'} onUpdate={onUpdate} />

      <SavedStatusCard pack={pack} online={online} now={now} onUpdate={onUpdate} />

      <HaltList
        stops={model.stops}
        located={located}
        scheduled={scheduled}
        timetableCurrent={pack.timetableCurrent ?? null}
        delay={delay}
        reportedAt={reportedAt}
        usual={usual}
      />
    </div>
  );
}

type HaltGroup = { halt: PlacedStop | null; passes: PlacedStop[] };

/**
 * Halts, each followed by a collapsed group of the stations the train passes without stopping before the next halt.
 * Pass-through points are orientation only (passenger lists show halts), so they stay hidden until a halt is tapped.
 */
function HaltList({
  stops,
  located,
  scheduled,
  timetableCurrent,
  delay,
  reportedAt,
  usual,
}: {
  stops: PlacedStop[];
  located: Located | null;
  scheduled: TimetablePosition;
  timetableCurrent: boolean | null;
  delay: Delay | null;
  reportedAt: string | null;
  usual: Map<string, number>;
}) {
  const groups = useMemo(() => {
    const out: HaltGroup[] = [];
    for (const s of stops) {
      if (s.isHalt) out.push({ halt: s, passes: [] });
      else {
        if (out.length === 0) out.push({ halt: null, passes: [] });
        out[out.length - 1].passes.push(s);
      }
    }
    return out;
  }, [stops]);
  const [open, setOpen] = useState<ReadonlySet<number>>(new Set());
  const toggle = (i: number) =>
    setOpen((prev) => {
      const next = new Set(prev);
      if (!next.delete(i)) next.add(i);
      return next;
    });
  const hasPasses = groups.some((g) => g.passes.length > 0);

  return (
    <section className="rv-card" aria-label="Halts">
      <h2 className="h5 mb-2">Halts</h2>
      <ol className="rv-onboard-halts list-unstyled mb-0">
        {groups.map((g, i) => {
          const expanded = open.has(i);
          const count = g.passes.length;
          const state = g.halt ? haltState(g.halt, located, scheduled) : haltState(g.passes[0], located, scheduled);
          const eta = g.halt && state === 'upcoming' && i > 0 ? haltEta(g.halt, delay, usual) : null;
          const label = (
            <>
              <span className="rv-onboard-dot" aria-hidden />
              <span className="flex-grow-1 min-w-0">
                {g.halt ? (
                  <span className="d-block text-truncate">
                    {g.halt.name} <span className="rv-mono text-faint small">{g.halt.code}</span>
                  </span>
                ) : null}
                {count > 0 && (
                  <span className="d-flex align-items-center gap-1 small text-faint">
                    {expanded ? <ChevronDown size={13} aria-hidden /> : <ChevronRight size={13} aria-hidden />}
                    {count} {count === 1 ? 'station' : 'stations'} without stop
                  </span>
                )}
              </span>
              {g.halt && (
                <span className="rv-mono small text-muted-rv text-end">
                  {time(g.halt.arrival ?? g.halt.departure)}
                  {eta && (
                    <span className="d-block rv-eta" data-basis={eta.basis} title={eta.basis === 'current' ? 'Expected with the current delay' : 'Usual arrival over recent runs'}>
                      {eta.basis === 'current' ? '~' : 'usu. '}
                      {formatLocalTime(eta.iso)}
                    </span>
                  )}
                </span>
              )}
            </>
          );
          return (
            <Fragment key={g.halt?.sequence ?? `lead-${i}`}>
              <li data-state={state}>
                {count > 0 ? (
                  <button type="button" className="rv-onboard-halt-btn" aria-expanded={expanded} onClick={() => toggle(i)}>
                    {label}
                  </button>
                ) : (
                  label
                )}
              </li>
              {expanded &&
                g.passes.map((p) => (
                  <li key={p.sequence} data-pass data-state={haltState(p, located, scheduled)}>
                    <span className="rv-onboard-dot" aria-hidden />
                    <span className="flex-grow-1 min-w-0 text-truncate">
                      {p.name} <span className="rv-mono text-faint small">{p.code}</span>
                      <span className="d-block small text-faint">passes, no stop</span>
                    </span>
                    <span className="rv-mono small text-muted-rv">{time(p.arrival ?? p.departure)}</span>
                  </li>
                ))}
            </Fragment>
          );
        })}
      </ol>
      <p className="small text-faint mt-2 mb-0">
        {timetableCurrent === false ? 'Scheduled times (IST) from an older timetable (about 2016); they may have changed.' : 'Scheduled times (IST).'}{' '}
        {hasPasses && 'Tap a halt to see the stations passed before the next one (scheduled passing times). '}
        {located ? 'Passed and next stations follow your GPS position.' : 'Without GPS, passed stations assume on-time running.'}
        {delay && delay.minutes !== 0
          ? ` Times with ~ are expected arrivals, ${delayNote(delay, reportedAt)}.`
          : usual.size > 0
            ? ' Times with "usu." are usual arrivals: the average delay over recent runs.'
            : ''}
      </p>
    </section>
  );
}

function TrackingBody({
  state,
  reading,
  network,
  total,
  stops,
  now,
  sharing,
  delay,
  reportedAt,
  usual,
}: {
  state: TrackingState;
  reading: TrackingReading | null;
  network: NetworkEstimate | null;
  total: number;
  stops: PlacedStop[];
  now: number;
  /** The passenger opted in to share this journey's position (the privacy note must say so). */
  sharing: boolean;
  delay: Delay | null;
  reportedAt: string | null;
  usual: Map<string, number>;
}) {
  if (state === 'off') {
    return (
      <p className="small text-muted-rv mb-0">
        GPS works without mobile data.{' '}
        {sharing
          ? "You chose to share this journey's position (see \"Share this train's position\" below); nothing else leaves this device."
          : 'Your position stays on this device; it is not sent anywhere.'}
        {isNativeApp() && ' Tracking continues with the screen off; Android shows a notification while it runs.'}
      </p>
    );
  }
  if (state === 'denied') return <Banner tone="warn">Location permission was refused. Allow location for this site in your browser settings to track your journey.</Banner>;
  if (state === 'unavailable') return <Banner tone="warn">This browser has no location support.</Banner>;
  if (network) return <NetworkPosition estimate={network} lastGps={reading?.located?.onRoute ? reading.fix.timestamp : null} now={now} />;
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
  const passing = located.atHalt ? null : passingPoint(stops, located.alongKm);
  const percent = total > 0 ? Math.min(100, (located.alongKm / total) * 100) : null;
  const nextEta = located.nextHalt ? haltEta(located.nextHalt, delay, usual) : null;
  const etaText = nextEta && (
    <span className="rv-eta" data-basis={nextEta.basis} title={nextEta.basis === 'current' ? delayNote(delay!, reportedAt) : 'Average delay over recent runs'}>
      {' '}
      · {nextEta.basis === 'current' ? 'expected' : 'usually'} {formatLocalTime(nextEta.iso)}
    </span>
  );
  return (
    <>
      <div className="row g-3 align-items-center">
        <div className="col-12 col-sm-5">
          <Speedometer kmh={speedKmh} />
        </div>
        <div className="col-12 col-sm-7">
          <div className="rv-stat-label">{located.atHalt ? 'At' : 'Next halt'}</div>
          <div className="fs-5 fw-semibold text-truncate">{(located.atHalt ?? located.nextHalt)?.name ?? 'End of route'}</div>
          {!located.atHalt && located.nextHalt && (
            <div className="small text-muted-rv">
              {located.kmToNext !== null && `${located.kmToNext.toFixed(1)} km away · `}scheduled {time(located.nextHalt.arrival ?? located.nextHalt.departure)}
              {etaText}
            </div>
          )}
          {delay?.basis === 'gps' && <div className="small text-faint">Running {formatDelay(delay.minutes)} by your GPS against the timetable (estimate)</div>}
          {passing && (
            <div className="small text-faint">
              Passing {passing.name} <span className="rv-mono">{passing.code}</span> (no stop)
            </div>
          )}
          <div className="small text-muted-rv mt-2">
            At this speed: <span className="fw-semibold text-body">{minutes !== null ? `about ${minutes} min` : '—'}</span>{' '}
            <span className="text-faint">to the next halt (rough estimate)</span>
          </div>
        </div>
      </div>
      {located.atHalt && located.nextHalt && (
        <div className="small text-muted-rv mt-2">
          Next: {located.nextHalt.name}, {located.kmToNext?.toFixed(1)} km · scheduled {time(located.nextHalt.arrival ?? located.nextHalt.departure)}
          {etaText}
        </div>
      )}
      {percent !== null && (
        <div className="rv-progress mt-3" role="progressbar" aria-label="Distance along the route" aria-valuenow={Math.round(percent)} aria-valuemin={0} aria-valuemax={100}>
          <span style={{ width: `${percent}%` }} />
        </div>
      )}
      {total > 0 && (
        <div className="small text-muted-rv mt-1">
          About {Math.round(located.alongKm)} km covered · {Math.round(Math.max(0, total - located.alongKm))} km to the destination{' '}
          <span className="text-faint">(along the saved route line)</span>
        </div>
      )}
      {meta}
    </>
  );
}

/**
 * Approximate position from the mobile network cells the phone sees, while GPS has no usable fix. Shown as a stretch
 * of line between halts with its range, labelled as an estimate: it is never presented as GPS.
 */
function NetworkPosition({ estimate, lastGps, now }: { estimate: NetworkEstimate; lastGps: number | null; now: number }) {
  const { passed, ahead, near, rangeKm } = estimate;
  const age = Math.max(0, Math.round((now - estimate.timestamp) / 1000));
  return (
    <>
      <div className="rv-stat-label">Approximate position</div>
      <div className="fs-5 fw-semibold">
        {near ? `Near ${near.name}` : `Between ${passed?.name ?? 'the start'} and ${ahead?.name ?? 'the end of the route'}`}
      </div>
      {near && (passed || ahead) && (
        <div className="small text-muted-rv">
          Somewhere between {passed?.name ?? 'the start'} and {ahead?.name ?? 'the end of the route'}
        </div>
      )}
      <div className="small text-faint mt-2">
        <span
          className="rv-badge me-2"
          data-type="estimated"
          title="Estimated from the mobile network towers your phone sees, matched with where passengers' phones heard them before. Not GPS; it can be several kilometres off."
        >
          Mobile network (approx.)
        </span>
        ±{Math.max(1, Math.round(rangeKm))} km · {estimate.matched} of {estimate.seen} towers recognised · {formatAge(age)}
      </div>
      <p className="small text-faint mt-1 mb-0">
        {lastGps !== null
          ? `The halt list and the alarm still use your last GPS position (${formatAge(Math.max(0, Math.round((now - lastGps) / 1000)))}).`
          : 'No usable GPS position: the halt list follows the timetable.'}{' '}
        Sitting near a window helps GPS.
      </p>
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
            {live.location.type !== 'unknown' && <LocationBadge type={live.location.type} passengers={live.location.contributors} />}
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
            {/* The kind of data (reported / estimated / timetable) is shown, not who supplied it. */}
            <div>
              <dt className="d-inline fw-normal text-faint">{live.provider ? 'Reported: ' : 'Based on: '}</dt>
              <dd className="d-inline">
                {live.provider ? (live.last_reported_at ? `${formatLocalTime(live.last_reported_at, true)} IST` : 'time not given') : 'the timetable (no running data)'}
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

function haltState(s: PlacedStop, located: Located | null, scheduled: TimetablePosition): 'passed' | 'current' | 'upcoming' {
  if (located) {
    if (located.atHalt?.sequence === s.sequence) return 'current';
    // A station without coordinates is ordered by sequence against the last halt behind the position.
    if (s.alongKm === null) return located.previousHalt && s.sequence <= located.previousHalt.sequence ? 'passed' : 'upcoming';
    return s.alongKm < located.alongKm ? 'passed' : 'upcoming';
  }
  if (scheduled.state === 'finished') return 'passed';
  if (scheduled.state === 'not_started') return 'upcoming';
  if (scheduled.state === 'at') return s.sequence === scheduled.stop.sequence ? 'current' : s.sequence < scheduled.stop.sequence ? 'passed' : 'upcoming';
  return s.sequence <= scheduled.previous.sequence ? 'passed' : 'upcoming';
}
