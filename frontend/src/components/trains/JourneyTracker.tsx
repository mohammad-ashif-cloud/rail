'use client';

import dynamic from 'next/dynamic';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import axios from 'axios';
import { CircleAlert, RefreshCw } from 'lucide-react';
import { api } from '@/lib/api/client';
import { describeError } from '@/lib/api/errors';
import type { Disruption, LiveStatus, TimetableSource, NearbyTrainsResponse, Punctuality, TrackGeometry, TrainSchedule, TrainStop } from '@/lib/api/types';
import { providerData, useProvider } from '@/lib/api/useProvider';
import { CardTitle, useCardCollapse } from '@/components/ui/CollapsibleCard';
import { formatDelay, formatLocalTime, RUNNING_STATUS_LABELS, todayInIndia } from '@/lib/format';
import { formatJourneyDate, parts, relativeDay } from '@/lib/journey/dates';
import { formatKm, routeDistance, type RouteDistance } from '@/lib/journey/distance';
import { expectedArrival, reportedDelay, usualDelays } from '@/lib/journey/eta';
import { basisDescription, clock, progressLabel, timelineRows } from '@/lib/journey/timeline';
import { filterNearby, type RelativeFilter, type SourceFilter } from '@/lib/trains/nearby';
import { Banner } from '@/components/ui/Banner';
import { DemoBadge, FreshnessBadge, LocationBadge } from '@/components/ui/Badges';
import { DatePicker } from '@/components/ui/DatePicker';
import { OnboardPrompt } from '@/components/onboard/OnboardPrompt';
import { Skeleton } from '@/components/ui/Skeleton';
import { DisruptionNotice } from './DisruptionNotice';
import { JourneyTimeline } from './JourneyTimeline';
import { NearbyFilters, NearbyLegend, NearbyTrains, type NearbyState } from './NearbyTrains';
import { CoachCard, PunctualityCard, TravelTools } from './TrainInsights';

const JourneyMap = dynamic(() => import('./map/JourneyMap'), {
  ssr: false,
  loading: () => <div className="rv-jmap rv-jmap-loading-box small text-faint">Loading map…</div>,
});

const POLL_MS = 60_000;
const WEEKDAY = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as const;

type Result = { date: string; live: LiveStatus | null; error: string | null };
type Selection = { sequence: number; from: 'map' | 'timeline' } | null;

/**
 * Journey status, station timeline and geographic route map for one train, for a selectable journey date.
 * Only data for the selected date is ever shown: responses for an earlier selection are discarded.
 */
export function JourneyTracker({
  trainNumber,
  trainName,
  stops,
  aside,
  timetableLabel,
  timetableSource,
}: {
  trainNumber: string;
  trainName?: string;
  stops: TrainStop[];
  aside?: ReactNode;
  /** Source label of the stops' timetable (from the route response). */
  timetableLabel?: string;
  /** Which timetable the stops come from (saved with an offline journey). */
  timetableSource?: TimetableSource;
}) {
  const today = useMemo(() => todayInIndia(), []);
  const [date, setDate] = useState(today);
  const [result, setResult] = useState<Result | null>(null);
  const [fetching, setFetching] = useState(false);
  const [reload, setReload] = useState(0);
  const [selection, setSelection] = useState<Selection>(null);
  const phaseRef = useRef<LiveStatus['phase'] | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    let active = true;
    const load = () => {
      setFetching(true);
      return api
        .get<{ data: LiveStatus }>(`/trains/${trainNumber}/live`, { params: { date }, signal: controller.signal })
        .then((r) => {
          // Stale-response guard: an answer for another date (or after a newer selection) is dropped.
          if (!active || r.data.data.journey_date !== date) return;
          phaseRef.current = r.data.data.phase;
          setResult({ date, live: r.data.data, error: null });
        })
        .catch((e) => {
          if (!active || axios.isCancel(e)) return;
          setResult({ date, live: null, error: describeError(e) });
        })
        .finally(() => {
          if (active) setFetching(false);
        });
    };
    phaseRef.current = null;
    void load();
    // Only a journey that may be running changes; past and future dates are not polled.
    const id = setInterval(() => {
      if (document.visibilityState === 'visible' && phaseRef.current === 'current') void load();
    }, POLL_MS);
    return () => {
      active = false;
      controller.abort();
      clearInterval(id);
    };
  }, [trainNumber, date, reload]);

  const loading = result?.date !== date;
  const live = !loading ? (result?.live ?? null) : null;
  const error = !loading ? (result?.error ?? null) : null;
  const rows = useMemo(() => timelineRows(stops, live), [stops, live]);

  // Current provider data (cached server-side; each is optional and the page works without it).
  const schedule = providerData(useProvider<TrainSchedule>(`/trains/${trainNumber}/schedule`));
  const track = providerData(useProvider<TrackGeometry>(`/trains/${trainNumber}/track`));
  const disruptions = providerData(useProvider<Disruption[]>(`/trains/${trainNumber}/disruptions`));
  const punctuality = useProvider<Punctuality>(`/trains/${trainNumber}/punctuality`);
  const punctualityData = providerData(punctuality);
  const usual = useMemo(() => usualDelays(punctualityData), [punctualityData]);
  const trackCoordinates = track?.coordinates ?? null;
  const distance = useMemo(() => routeDistance(stops, live, trackCoordinates), [stops, live, trackCoordinates]);
  const runDays = schedule?.train.run_days ?? null;
  const dayHint = useMemo(
    () => (runDays && runDays.length > 0 ? (iso: string) => (runDays.includes(WEEKDAY[parts(iso).weekday]) ? 'runs' : 'not-running') : undefined),
    [runDays],
  );
  const platforms = useMemo(() => {
    const map = new Map<string, string>();
    for (const s of schedule?.route ?? []) if (s.station && s.platform) map.set(s.station.code, s.platform);
    return map;
  }, [schedule]);

  // Nearby trains: only for a journey in progress; answers for another date are dropped.
  const [nearbyReload, setNearbyReload] = useState(0);
  const [nearbyResult, setNearbyResult] = useState<{ key: string; value: NearbyState } | null>(null);
  const [relativeFilter, setRelativeFilter] = useState<RelativeFilter>('all');
  const [sourceFilter, setSourceFilter] = useState<SourceFilter>('all');
  const nearbyKey = live?.phase === 'current' ? `${date}#${nearbyReload}` : null;
  useEffect(() => {
    if (!nearbyKey) return;
    const controller = new AbortController();
    let active = true;
    const load = () =>
      api
        .get<NearbyTrainsResponse>(`/trains/${trainNumber}/nearby-trains`, { params: { date, limit: 30 }, signal: controller.signal })
        .then((r) => {
          if (active && r.data.selected_train.journey_date === date) setNearbyResult({ key: nearbyKey, value: { state: 'done', data: r.data, error: null } });
        })
        .catch((e) => {
          if (active && !axios.isCancel(e)) setNearbyResult({ key: nearbyKey, value: { state: 'error', data: null, error: describeError(e) } });
        });
    void load();
    const id = setInterval(() => {
      if (document.visibilityState === 'visible') void load();
    }, POLL_MS);
    return () => {
      active = false;
      controller.abort();
      clearInterval(id);
    };
  }, [nearbyKey, trainNumber, date]);
  const nearby: NearbyState = !nearbyKey
    ? { state: 'idle', data: null, error: null }
    : nearbyResult?.key === nearbyKey
      ? nearbyResult.value
      : // While refreshing the same date, keep showing the previous answer.
        nearbyResult && nearbyResult.key.startsWith(`${date}#`) && nearbyResult.value.state === 'done'
        ? nearbyResult.value
        : { state: 'loading', data: null, error: null };
  const nearbyData = nearby.state === 'done' ? nearby.data : null;
  const nearbyTrains = useMemo(() => nearbyData?.nearby_trains ?? [], [nearbyData]);
  const filteredNearby = useMemo(() => filterNearby(nearbyTrains, relativeFilter, sourceFilter), [nearbyTrains, relativeFilter, sourceFilter]);

  const changeDate = (next: string) => {
    if (next === date) return;
    setSelection(null);
    setDate(next);
  };
  const selectFromTimeline = useCallback((sequence: number) => setSelection({ sequence, from: 'timeline' }), []);
  const selectFromMap = useCallback((sequence: number) => setSelection({ sequence, from: 'map' }), []);

  const relative = relativeDay(date, today);
  const statusCard = useCardCollapse(true);
  const routeCard = useCardCollapse(true);
  const nearbyCard = useCardCollapse(false);

  /*
   * Layout: the two-column section (status + main | map) is its own container, and the sticky map column
   * can only move inside it, so it never slides over Seats & fare or the footer below.
   */
  return (
    <>
      <div className="rv-journey-layout">
        <section className="rv-card rv-journey-status" aria-label="Journey status" {...statusCard.cardProps}>
          <div className="rv-card-head d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
              <CardTitle open={statusCard.open} onToggle={statusCard.toggle}>
                Journey status
              </CardTitle>
              <div className="small text-faint">
                Journey starting {formatJourneyDate(date)}
                {relative === 'today' ? ' (today)' : ''}
              </div>
            </div>
            <div className="d-flex gap-2 align-items-center">
              <DatePicker
                value={date}
                onChange={changeDate}
                today={today}
                label="Journey start date"
                dayHint={dayHint}
                hintSource={dayHint ? 'current timetable' : undefined}
              />
              <button
                type="button"
                className="btn btn-sm btn-rv-ghost"
                onClick={() => setReload((n) => n + 1)}
                aria-label="Refresh status"
                disabled={fetching}
              >
                <RefreshCw size={14} className={fetching ? 'rv-spin' : undefined} />
              </button>
            </div>
          </div>

          {disruptions && disruptions.length > 0 && <DisruptionNotice disruptions={disruptions} date={date} />}

          <div aria-live="polite">
            {loading ? (
              <div className="d-flex flex-column gap-2" data-testid="status-loading">
                <Skeleton height={18} width="50%" />
                <Skeleton height={14} />
                <Skeleton height={14} width="80%" />
              </div>
            ) : error ? (
              <Banner tone="warn">
                <span className="d-inline-flex align-items-center gap-2 flex-wrap">
                  <CircleAlert size={15} aria-hidden /> {error}
                  <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => setReload((n) => n + 1)}>
                    Try again
                  </button>
                </span>
                <span className="d-block small mt-1">The scheduled stations are still shown below.</span>
              </Banner>
            ) : live ? (
              <StatusBody live={live} usual={usual} destinationName={stops[stops.length - 1]?.station?.name ?? null} distance={distance} />
            ) : null}
          </div>

          {!loading && live?.phase !== 'past' && (
            <OnboardPrompt
              trainNumber={trainNumber}
              trainName={trainName ?? trainNumber}
              journeyDate={date}
              stops={stops}
              track={track?.coordinates ?? null}
              live={live}
              usual={usual}
              timetableLabel={timetableLabel}
              timetableCurrent={timetableSource ? timetableSource === 'railradar' : null}
            />
          )}
        </section>

        <div className="rv-journey-side">
          <section className="rv-card mb-3" aria-label="Route map" {...routeCard.cardProps}>
            <div className="rv-card-head d-flex justify-content-between align-items-baseline gap-2 mb-2">
              <CardTitle open={routeCard.open} onToggle={routeCard.toggle}>
                Route
              </CardTitle>
              {live && live.location.type !== 'unknown' && live.phase !== 'future' && <LocationBadge type={live.location.type} passengers={live.location.contributors} />}
            </div>
            <JourneyMap
              rows={rows}
              live={live}
              selected={selection?.sequence ?? null}
              flyToSelected={selection?.from === 'timeline'}
              onSelect={selectFromMap}
              track={track?.coordinates ?? null}
              nearby={filteredNearby}
              trainName={trainName}
            />
            {nearbyTrains.length > 0 && (
              <div className="mt-2">
                <NearbyFilters relative={relativeFilter} source={sourceFilter} onRelative={setRelativeFilter} onSource={setSourceFilter} />
                <NearbyLegend />
              </div>
            )}
            <ul className="rv-map-legend small text-muted-rv mt-2 mb-1">
              {track ? (
                <li data-line="route-track">This train&apos;s route along the railway track</li>
              ) : (
                <li data-line="approx">Approximate route between scheduled stations — not surveyed track geometry</li>
              )}
              <li data-line="track">OpenStreetMap railway track (basemap)</li>
            </ul>
            {live && live.location.type !== 'unknown' && live.phase !== 'future' && (
              <p className="small text-faint mb-0">
                Train marker: {live.location.label.toLowerCase()}
                {live.location.type !== 'reported' && ', not a GPS position'}
                {live.phase === 'past' && ' (archived for this date)'}.
              </p>
            )}
          </section>
          {aside}
        </div>

        <div className="rv-journey-main">
          {live && live.phase !== 'current' ? (
            <section className="rv-card" aria-label="Nearby trains on this route" {...nearbyCard.cardProps}>
              <CardTitle open={nearbyCard.open} onToggle={nearbyCard.toggle} head className="h5 mb-1">
                Nearby trains on this route
              </CardTitle>
              <p className="small text-muted-rv mb-0">
                Shown for a journey in progress. {live.phase === 'future' ? 'This journey has not started yet.' : 'This journey date is in the past.'}
              </p>
            </section>
          ) : (
            <NearbyTrains state={nearby} filtered={filteredNearby} onRefresh={() => setNearbyReload((n) => n + 1)} />
          )}
          <JourneyTimeline
            rows={rows}
            live={live}
            journeyDate={date}
            selected={selection?.sequence ?? null}
            scrollToSelected={selection?.from === 'map'}
            onSelect={selectFromTimeline}
            platforms={platforms}
            timetableLabel={timetableLabel}
            usual={usual}
            distance={distance}
          />
          <PunctualityCard state={punctuality} />
          <CoachCard trainNumber={trainNumber} stops={stops} />
        </div>
      </div>

      {/* Below the two-column section, in normal document flow. */}
      <div className="rv-journey-below">
        <TravelTools trainNumber={trainNumber} stops={stops} schedule={schedule} today={today} />
      </div>
    </>
  );
}

/** "08:33 (+1)" for a time on a later day of the journey. */
const withDay = (c: { time: string; dayOffset: number } | null) => (c ? `${c.time}${c.dayOffset > 0 ? ` (+${c.dayOffset})` : ''}` : '—');

function StatusBody({
  live,
  usual,
  destinationName,
  distance,
}: {
  live: LiveStatus;
  usual: Map<string, number>;
  destinationName: string | null;
  distance: RouteDistance | null;
}) {
  const label = progressLabel(live);
  const hasRunningData = live.timeline_basis !== 'none' || live.provider !== null;
  const first = live.stops[0];
  const last = live.stops[live.stops.length - 1];
  const departs = clock(first?.scheduled_departure ?? null, live.journey_date);
  const arrives = clock(last?.scheduled_arrival ?? null, live.journey_date);
  const delay = reportedDelay(live);
  const next = live.next_station;
  // The backend's expected_arrival (scheduled + reported delay) wins; otherwise the station's usual delay.
  const nextUsual = next && !next.expected_arrival ? expectedArrival(next.scheduled_arrival, next.code, null, usual) : null;
  const destination = live.phase !== 'past' && last ? expectedArrival(last.scheduled_arrival, last.station_code, delay, usual) : null;

  return (
    <>
      <div className="d-flex flex-wrap gap-2 mb-3">
        <span className="rv-chip rv-phase-chip" data-phase={live.phase}>
          {live.phase === 'past' && live.timeline_basis === 'none' ? 'Historical timetable' : live.phase_label}
        </span>
        {hasRunningData && <span className="rv-chip">{RUNNING_STATUS_LABELS[live.running_status]}</span>}
        {live.location.type !== 'unknown' && <LocationBadge type={live.location.type} passengers={live.location.contributors} />}
        {live.provider && <FreshnessBadge freshness={live.freshness} />}
        {live.provider?.is_demo && <DemoBadge />}
      </div>

      {hasRunningData ? (
        <div className="row g-3 mb-3">
          <div className="col-6 col-md-3">
            <div className="rv-stat-label">Delay</div>
            <div className="fw-semibold">{live.provider?.is_demo ? 'Not reported' : formatDelay(live.delay_minutes)}</div>
          </div>
          <div className="col-6 col-md-3">
            <div className="rv-stat-label">Speed</div>
            <div className="fw-semibold">{live.speed_kmh !== null ? `${live.speed_kmh} km/h` : 'Not reported'}</div>
          </div>
          <div className="col-6 col-md-3">
            <div className="rv-stat-label">{live.last_station_reported ? 'Last reported' : 'Last point'}</div>
            <div className="fw-semibold text-truncate">{live.last_station?.name ?? '—'}</div>
          </div>
          <div className="col-6 col-md-3">
            <div className="rv-stat-label">Next point</div>
            <div className="fw-semibold text-truncate">{live.next_station?.name ?? '—'}</div>
            {live.next_station && (
              <div className="small text-muted-rv">
                {live.next_station.schedule_source === 'open_dataset' ? 'Historical timetable' : 'Scheduled'}{' '}
                {formatLocalTime(live.next_station.scheduled_arrival)}
                {live.next_station.expected_arrival && <> · expected {formatLocalTime(live.next_station.expected_arrival)}</>}
                {nextUsual && (
                  <span className="rv-eta" title={`Average arrival delay here over recent runs: ${formatDelay(nextUsual.minutes)}`}>
                    {' '}
                    · usually {formatLocalTime(nextUsual.iso)}
                  </span>
                )}
              </div>
            )}
          </div>
        </div>
      ) : (
        <div className="row g-3 mb-3">
          <div className="col-6">
            <div className="rv-stat-label">Scheduled departure</div>
            <div className="fw-semibold rv-mono">{departs ? departs.time : '—'}</div>
          </div>
          <div className="col-6">
            <div className="rv-stat-label">Scheduled arrival</div>
            <div className="fw-semibold rv-mono">
              {arrives ? arrives.time : '—'}
              {arrives && arrives.dayOffset > 0 && <sup className="rv-day-offset">+{arrives.dayOffset}</sup>}
            </div>
          </div>
        </div>
      )}

      {distance && (
        <div className="row g-3 mb-3" aria-label="Distance">
          <div className="col-4">
            <div className="rv-stat-label">{distance.next ? `To ${distance.next.name}` : 'Next halt'}</div>
            <div className="fw-semibold">{distance.next ? formatKm(distance.next.km) : '—'}</div>
          </div>
          <div className="col-4">
            <div className="rv-stat-label">To destination</div>
            <div className="fw-semibold">{formatKm(distance.leftKm)}</div>
          </div>
          <div className="col-4">
            <div className="rv-stat-label">Covered</div>
            <div className="fw-semibold">
              {formatKm(distance.coveredKm)} <span className="small text-faint fw-normal">of {formatKm(distance.totalKm)}</span>
            </div>
          </div>
          {distance.basis !== 'reported' && (
            <div className="col-12 small text-faint mt-1">
              {distance.basis === 'estimated' ? 'Distances from an estimated position, not GPS.' : 'Distances from the timetable position, assuming on-time running.'}
            </div>
          )}
        </div>
      )}

      {destination && arrives && (
        <p className="small mb-3">
          <span className="text-faint">Arrival at {destinationName ?? last?.station_code ?? 'the destination'}: </span>
          <span className="rv-eta" data-basis={destination.basis}>
            {destination.basis === 'current' ? 'expected' : 'usually'} <span className="rv-mono">{withDay(clock(destination.iso, live.journey_date))}</span>
          </span>{' '}
          <span className="text-faint">
            {destination.basis === 'current'
              ? `(scheduled ${withDay(arrives)}, if the reported ${formatDelay(destination.minutes)} holds)`
              : `(scheduled ${withDay(arrives)}; on average ${formatDelay(destination.minutes)} over recent runs)`}
          </span>
        </p>
      )}

      {label && live.progress.percent !== null && (
        <div className="mb-3">
          <div className="d-flex justify-content-between small text-faint mb-1">
            <span>{label}</span>
            <span className="rv-mono">{Math.round(live.progress.percent)}%</span>
          </div>
          <div
            className="rv-progress"
            data-basis={live.progress.basis}
            role="progressbar"
            aria-label={label}
            aria-valuenow={Math.round(live.progress.percent)}
            aria-valuemin={0}
            aria-valuemax={100}
          >
            <span style={{ width: `${live.progress.percent}%` }} />
          </div>
        </div>
      )}

      <p className="small text-muted-rv mb-2">{basisDescription(live)}</p>
      {!live.running_days_verified && (
        <p className="small text-faint mb-2">
          Running days for this train are not in our data, so it may not run on {formatJourneyDate(live.journey_date)}.
        </p>
      )}

      <dl className="small mb-0 text-muted-rv">
        <div>
          <dt className="d-inline fw-normal text-faint">Source: </dt>
          <dd className="d-inline">{live.provider ? (live.provider.is_demo ? 'Demo data (development only)' : 'Live running data') : live.location.basis === 'passengers' ? "Passengers' GPS (position only; no delay or station reports)" : 'Timetable (no running data for this date)'}</dd>
        </div>
        <div>
          <dt className="d-inline fw-normal text-faint">Last reported: </dt>
          <dd className="d-inline">{live.last_reported_at ? `${formatLocalTime(live.last_reported_at, true)} IST` : 'Not applicable'}</dd>
        </div>
      </dl>
      {live.notes.length > 0 && (
        <ul className="small text-faint mt-2 mb-0 ps-3">
          {live.notes.map((n) => (
            <li key={n}>{n}</li>
          ))}
        </ul>
      )}
    </>
  );
}
