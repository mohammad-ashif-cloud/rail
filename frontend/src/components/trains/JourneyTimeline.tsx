'use client';

import Link from 'next/link';
import { Fragment, useEffect, useRef, useState } from 'react';
import { Check, ExternalLink, MapPin, Navigation, XCircle } from 'lucide-react';
import type { JourneyStop, LiveStatus } from '@/lib/api/types';
import { formatDelay, formatLocalTime } from '@/lib/format';
import { addDays, formatJourneyDate, parts } from '@/lib/journey/dates';
import { formatKm, type RouteDistance } from '@/lib/journey/distance';
import { expectedArrival, reportedDelay } from '@/lib/journey/eta';
import { clock, currentIndex, scheduledTimes, visibleRows, type DisplayState, type TimelineRow } from '@/lib/journey/timeline';
import { LocationBadge } from '@/components/ui/Badges';

const STATE_TEXT: Record<DisplayState, string> = {
  passed: 'Passed (reported)',
  current: 'Last reported station',
  'due-passed': 'Due to have passed per timetable (not confirmed)',
  'due-current': 'Timetable position (not confirmed)',
  upcoming: 'Upcoming',
  scheduled: 'Scheduled',
};

const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

const DISTANCE_BASIS: Record<RouteDistance['basis'], string> = {
  reported: 'from the reported position',
  estimated: 'estimated from the last report',
  scheduled: 'by the timetable, assuming on-time running',
};

type Clock = { time: string; dayOffset: number } | null;

function Time({ value, fallback }: { value: Clock; fallback?: string }) {
  if (!value) return <span className="text-faint">{fallback ?? '—'}</span>;
  return (
    <>
      {value.time}
      {value.dayOffset > 0 && (
        <sup className="rv-day-offset" title={`Day ${value.dayOffset + 1} of the journey`}>
          +{value.dayOffset}
        </sup>
      )}
    </>
  );
}

/**
 * The second line under a scheduled time: the reported actual time, else the expected time (scheduled + the reported
 * delay), else the usual time over recent runs. Red = late, green = on time or early.
 */
type Second = { kind: 'actual' | 'expected' | 'usual'; value: Clock; delay: number; title: string } | null;

function SecondTime({ second }: { second: Second }) {
  if (!second) return null;
  return (
    <span className="rv-journey-second" data-kind={second.kind} data-late={second.delay > 0 || undefined} title={second.title}>
      {second.kind === 'usual' && '~'}
      <Time value={second.value} />
    </span>
  );
}

export interface JourneyTimelineProps {
  rows: TimelineRow[];
  live: LiveStatus | null;
  journeyDate: string;
  selected: number | null;
  /** Scroll the selected station into view (selection came from the map). */
  scrollToSelected: boolean;
  onSelect: (sequence: number) => void;
  /** Station code -> platform from the provider's current timetable (can change on the day). */
  platforms?: Map<string, string>;
  /** Where the scheduled times come from, e.g. "Current timetable from RailRadar". */
  timetableLabel?: string;
  /** Station code -> average arrival delay over recent runs, for "usually" times. */
  usual?: Map<string, number>;
  /** Distance covered and to go, for the bar under the list (journey in progress with a position). */
  distance?: RouteDistance | null;
}

const NO_USUAL = new Map<string, number>();
const AHEAD: ReadonlySet<DisplayState> = new Set(['upcoming', 'due-current', 'due-passed', 'scheduled']);

/**
 * Journey timetable: arrival | route line | station | departure, grouped by journey day. Green check = passage
 * confirmed by the provider; amber = last reported station; violet dashed = timetable/estimate only (never passed).
 */
export function JourneyTimeline({
  rows,
  live,
  journeyDate,
  selected,
  scrollToSelected,
  onSelect,
  platforms,
  timetableLabel,
  usual = NO_USUAL,
  distance = null,
}: JourneyTimelineProps) {
  const [showAll, setShowAll] = useState(false);
  const list = useRef<HTMLOListElement>(null);
  const segment = live?.segment ?? null;
  const halts = visibleRows(rows, false, segment?.to ?? null);
  // A pass-through point selected on the map expands the list so it is visible.
  const expanded = showAll || (selected !== null && !halts.some((r) => r.stop.sequence === selected));
  const visible = expanded ? rows : halts;
  const passThrough = rows.filter((r) => !r.stop.is_halt).length;
  const current = currentIndex(rows);
  const cancelled = live?.running_status === 'cancelled' && live.timeline_basis === 'reported';
  const delay = reportedDelay(live);
  const showEta = !!live && live.phase !== 'past' && !cancelled;

  useEffect(() => {
    if (!scrollToSelected || selected === null) return;
    const el = list.current?.querySelector<HTMLElement>(`[data-sequence="${selected}"]`);
    el?.scrollIntoView({ block: 'nearest', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }, [selected, scrollToSelected]);

  const seconds = (row: TimelineRow, journey: JourneyStop | null): { arrival: Second; departure: Second } => {
    if (!journey) return { arrival: null, departure: null };
    const ahead = showEta && AHEAD.has(row.display);
    let arrival: Second = null;
    if (journey.actual_arrival) {
      const d = journey.arrival_delay_minutes ?? 0;
      arrival = { kind: 'actual', value: clock(journey.actual_arrival, journeyDate), delay: d, title: `Arrived (reported)${journey.arrival_delay_minutes !== null ? `, ${formatDelay(d)}` : ''}` };
    } else if (ahead && row.stop.is_halt && row.index > 0) {
      const eta = expectedArrival(journey.scheduled_arrival, journey.station_code, delay, usual);
      if (eta) {
        arrival =
          eta.basis === 'current'
            ? { kind: 'expected', value: clock(eta.iso, journeyDate), delay: eta.minutes, title: `Expected arrival if the reported ${formatDelay(eta.minutes)} holds` }
            : { kind: 'usual', value: clock(eta.iso, journeyDate), delay: eta.minutes, title: `Usual arrival: ${formatDelay(eta.minutes)} on average over recent runs` };
      }
    }
    let departure: Second = null;
    if (journey.actual_departure) {
      const d = journey.departure_delay_minutes ?? 0;
      departure = { kind: 'actual', value: clock(journey.actual_departure, journeyDate), delay: d, title: `Departed (reported)${journey.departure_delay_minutes !== null ? `, ${formatDelay(d)}` : ''}` };
    } else if ((ahead || (showEta && row.display === 'current' && live?.running_status === 'at_station')) && row.stop.is_halt && delay !== null) {
      // Ahead, or standing at the platform now: it has not left yet.
      const etd = expectedArrival(journey.scheduled_departure, null, delay, NO_USUAL);
      if (etd) departure = { kind: 'expected', value: clock(etd.iso, journeyDate), delay: etd.minutes, title: `Expected departure if the reported ${formatDelay(etd.minutes)} holds` };
    }
    return { arrival, departure };
  };

  return (
    <section className="rv-card" aria-label="Station timeline">
      <div className="d-flex justify-content-between align-items-center mb-2 gap-2 flex-wrap">
        <h2 className="h5 mb-0">Stations</h2>
        {passThrough > 0 && (
          <button type="button" className="btn btn-sm btn-rv-ghost" onClick={() => setShowAll(!expanded)} aria-pressed={expanded}>
            {expanded ? 'Show halts only' : `Show ${passThrough} pass-through points`}
          </button>
        )}
      </div>

      <ul className="rv-journey-legend small text-muted-rv" aria-label="Timeline legend">
        <li data-display="passed">Passed (reported)</li>
        <li data-display="current">Last reported</li>
        <li data-display="due-passed">Timetable / estimate</li>
        <li data-display="upcoming">Upcoming</li>
      </ul>

      {cancelled && (
        <div className="rv-journey-cancelled small mb-2" role="status">
          <XCircle size={14} aria-hidden /> The provider reported this journey as cancelled.
        </div>
      )}

      <div className="rv-journey-head small" aria-hidden>
        <span>Arrival</span>
        <span />
        <span>Station</span>
        <span>Departure</span>
      </div>

      <ol className="rv-journey" ref={list}>
        {visible.map((row, i) => {
          const { stop, journey, display } = row;
          const major = row.index === 0 || row.index === rows.length - 1;
          const isSelected = selected === stop.sequence;
          const name = stop.station?.name ?? 'Unknown station';
          const showSegment = segment !== null && row.index === current && live;
          const confirmedRow = display === 'current' && live;
          const times = scheduledTimes(row, journeyDate);
          const second = seconds(row, journey);
          const newDay = i === 0 || visible[i - 1].stop.day !== stop.day;
          const platform = stop.station ? platforms?.get(stop.station.code) : undefined;
          return (
            <Fragment key={stop.sequence}>
              {newDay && <DayHeader journeyDate={journeyDate} day={stop.day} />}
              <li data-sequence={stop.sequence} data-display={display} data-major={major} data-selected={isSelected}>
                <button
                  type="button"
                  className="rv-journey-stop"
                  aria-pressed={isSelected}
                  aria-label={`${name}, ${STATE_TEXT[display]}. Show on map`}
                  onClick={() => onSelect(stop.sequence)}
                >
                  <span className="rv-journey-time rv-mono small" title="Scheduled arrival">
                    <Time value={times.arrival} fallback={row.index === 0 ? 'Start' : undefined} />
                    <SecondTime second={second.arrival} />
                  </span>
                  <span className="rv-journey-node" aria-hidden>
                    {display === 'passed' && <Check size={10} strokeWidth={3.5} />}
                  </span>
                  <span className="min-w-0">
                    <span className={`d-block text-truncate ${stop.is_halt ? 'fw-medium text-body' : 'text-muted-rv'}`}>{name}</span>
                    <span className="d-block small text-faint">
                      {stop.distance_km !== null && <span className="rv-mono">{formatKm(stop.distance_km)}</span>}
                      {platform && (
                        <span className="rv-journey-pf" title="Platform per the current timetable; it can change on the day">
                          PF {platform}
                        </span>
                      )}
                    </span>
                    <span className="d-block small text-faint">
                      <span className="rv-mono">{stop.station?.code}</span>
                      {stop.is_halt ? (stop.halt_minutes ? ` · halt ${stop.halt_minutes} min` : '') : ' · passes without halt'}
                      {row.index === 0 && ' · origin'}
                      {row.index === rows.length - 1 && ' · destination'}
                    </span>
                  </span>
                  <span className="rv-journey-time rv-mono small" title="Scheduled departure">
                    <Time value={times.departure} fallback={row.index === rows.length - 1 ? 'End' : undefined} />
                    <SecondTime second={second.departure} />
                  </span>
                </button>

                <div className="rv-journey-extra">
                  {confirmedRow && (
                    <div className="rv-journey-card small">
                      <div className="fw-medium">
                        <MapPin size={13} aria-hidden /> {live.running_status === 'at_station' ? 'Reported at this station' : 'Last reported station'}
                        {live.phase === 'past' && ' (archived)'}
                      </div>
                      <div className="text-muted-rv">
                        {live.last_reported_at ? `${formatLocalTime(live.last_reported_at, true)} IST` : 'Time not reported'} · Reported
                        {live.delay_minutes !== null && <> · {formatDelay(live.delay_minutes)}</>}
                      </div>
                    </div>
                  )}
                  {display === 'due-current' && live && !showSegment && (
                    <div className="rv-journey-card small" data-weak>
                      {live.timeline_basis === 'estimated' ? 'Estimated' : 'Timetable'} position at this station — not a confirmed arrival.
                    </div>
                  )}
                  {showSegment && (
                    <div className="rv-journey-segment small" data-type={live.location.type}>
                      <Navigation size={13} aria-hidden />
                      <span>
                        {live.location.type === 'reported' ? 'Reported' : live.location.type === 'estimated' ? 'Estimated' : 'Timetable'} position between{' '}
                        <strong>{segmentName(rows, segment.from)}</strong> and <strong>{segmentName(rows, segment.to)}</strong>
                        {live.location.type !== 'reported' && ' — not a GPS position'}
                        {distance?.next && (
                          <>
                            {' '}
                            · {formatKm(distance.next.km)} to {distance.next.name}
                          </>
                        )}
                      </span>
                      <LocationBadge type={live.location.type} passengers={live.location.contributors} />
                    </div>
                  )}
                  {isSelected && stop.station && (
                    <Link href={`/stations/${stop.station.code}`} className="rv-journey-link small">
                      Station page for {name} <ExternalLink size={12} aria-hidden />
                    </Link>
                  )}
                </div>
              </li>
            </Fragment>
          );
        })}
      </ol>

      {distance && (
        <div
          className="rv-journey-distance"
          role="status"
          aria-label="Distance"
          title={`${formatKm(distance.coveredKm)} of ${formatKm(distance.totalKm)} covered. Distances ${DISTANCE_BASIS[distance.basis]}${
            live?.last_reported_at ? `, reported ${formatLocalTime(live.last_reported_at)} IST` : ''
          }.`}
        >
          {/* Phones: one line (details in the title). Larger screens: the full breakdown below it. */}
          <div className="rv-journey-distance-line">
            <span className="rv-journey-distance-next">{distance.next ? `${formatKm(distance.next.km)} to ${distance.next.name}` : 'At the destination'}</span>
            <span className="rv-journey-distance-phone small text-muted-rv">{formatKm(distance.leftKm)} left</span>
            {distance.basis !== 'reported' && (
              <span className="rv-journey-distance-phone rv-journey-distance-basis small">{distance.basis === 'estimated' ? 'est.' : 'timetable'}</span>
            )}
          </div>
          <div className="rv-journey-distance-wide small text-muted-rv">
            {formatKm(distance.leftKm)} to destination · {formatKm(distance.coveredKm)} of {formatKm(distance.totalKm)} covered
          </div>
          <div className="rv-journey-distance-wide small text-faint">
            Distances {DISTANCE_BASIS[distance.basis]}
            {live?.last_reported_at ? ` · reported ${formatLocalTime(live.last_reported_at)} IST` : ''}
          </div>
        </div>
      )}

      <p className="small text-faint mt-2 mb-0">
        Times are Indian Standard Time (IST); <sup>+1</sup> marks the following day. Scheduled times: {timetableLabel ?? 'open dataset timetable (about 2016)'}. Under a
        scheduled time: the reported actual time, or the expected time with the reported delay (red = late, green = on time)
        {showEta && usual.size > 0 && ', or ~ the usual time over recent runs'}.{showEta && ' Expected and usual times are estimates, not railway forecasts.'}
      </p>
    </section>
  );
}

function DayHeader({ journeyDate, day }: { journeyDate: string; day: number }) {
  const date = addDays(journeyDate, Math.max(0, day - 1));
  return (
    <li className="rv-journey-day" aria-hidden>
      <span>
        Day {day} · {WEEKDAYS[parts(date).weekday]}, {formatJourneyDate(date)}
      </span>
    </li>
  );
}

function segmentName(rows: TimelineRow[], code: string | null): string {
  if (!code) return 'unknown';
  return rows.find((r) => r.stop.station?.code === code)?.stop.station?.name ?? code;
}
