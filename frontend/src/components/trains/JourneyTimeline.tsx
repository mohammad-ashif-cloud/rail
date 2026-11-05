'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { Check, ExternalLink, MapPin, Navigation, XCircle } from 'lucide-react';
import type { LiveStatus } from '@/lib/api/types';
import { formatDelay, formatLocalTime } from '@/lib/format';
import { currentIndex, scheduledTimes, visibleRows, type DisplayState, type TimelineRow } from '@/lib/journey/timeline';
import { LocationBadge } from '@/components/ui/Badges';

const STATE_TEXT: Record<DisplayState, string> = {
  passed: 'Passed (reported)',
  current: 'Last reported station',
  'due-passed': 'Due to have passed per timetable (not confirmed)',
  'due-current': 'Timetable position (not confirmed)',
  upcoming: 'Upcoming',
  scheduled: 'Scheduled',
};

function Time({ value, fallback }: { value: { time: string; dayOffset: number } | null; fallback?: string }) {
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
}

/**
 * Journey progress timeline. Green check = passage confirmed by the provider; amber = last reported
 * station; violet dashed = timetable/estimate only (never shown as passed).
 */
export function JourneyTimeline({ rows, live, journeyDate, selected, scrollToSelected, onSelect, platforms, timetableLabel }: JourneyTimelineProps) {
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

  useEffect(() => {
    if (!scrollToSelected || selected === null) return;
    const el = list.current?.querySelector<HTMLElement>(`[data-sequence="${selected}"]`);
    el?.scrollIntoView({ block: 'nearest', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
  }, [selected, scrollToSelected]);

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

      <ol className="rv-journey" ref={list}>
        {visible.map((row) => {
          const { stop, journey, display } = row;
          const major = row.index === 0 || row.index === rows.length - 1;
          const isSelected = selected === stop.sequence;
          const name = stop.station?.name ?? 'Unknown station';
          const showSegment = segment !== null && row.index === current && live;
          const confirmedRow = display === 'current' && live;
          const times = scheduledTimes(row, journeyDate);
          return (
            <li key={stop.sequence} data-sequence={stop.sequence} data-display={display} data-major={major} data-selected={isSelected}>
              <span className="rv-journey-node" aria-hidden>
                {display === 'passed' && <Check size={10} strokeWidth={3.5} />}
              </span>
              <div className="rv-journey-body">
                <button
                  type="button"
                  className="rv-journey-stop"
                  aria-pressed={isSelected}
                  aria-label={`${name}, ${STATE_TEXT[display]}. Show on map`}
                  onClick={() => onSelect(stop.sequence)}
                >
                  <span className="min-w-0">
                    <span className={`d-block text-truncate ${stop.is_halt ? 'fw-medium text-body' : 'text-muted-rv'}`}>{name}</span>
                    <span className="d-block small text-faint">
                      <span className="rv-mono">{stop.station?.code}</span>
                      {stop.is_halt ? (stop.halt_minutes ? ` · halt ${stop.halt_minutes} min` : '') : ' · passes without halt'}
                      {stop.station && platforms?.get(stop.station.code) && (
                        <span title="Platform per RailRadar's current timetable; it can change on the day"> · PF {platforms.get(stop.station.code)}</span>
                      )}
                      {row.index === 0 && ' · origin'}
                      {row.index === rows.length - 1 && ' · destination'}
                    </span>
                  </span>
                  <span className="rv-journey-times rv-mono small">
                    <span title="Scheduled arrival">
                      <Time value={times.arrival} fallback={row.index === 0 ? 'start' : undefined} />
                    </span>
                    <span className="text-muted-rv" title="Scheduled departure">
                      <Time value={times.departure} fallback={row.index === rows.length - 1 ? 'end' : undefined} />
                    </span>
                  </span>
                </button>

                {journey && (journey.actual_arrival || journey.actual_departure) && (
                  <div className="rv-journey-actual small">
                    {journey.actual_arrival && (
                      <span className="rv-actual" data-late={(journey.arrival_delay_minutes ?? 0) > 0 || undefined}>
                        Arrived <span className="rv-mono">{formatLocalTime(journey.actual_arrival)}</span>
                        {journey.arrival_delay_minutes !== null && <> ({formatDelay(journey.arrival_delay_minutes)})</>}
                      </span>
                    )}
                    {journey.actual_departure && (
                      <span className="rv-actual" data-late={(journey.departure_delay_minutes ?? 0) > 0 || undefined}>
                        Departed <span className="rv-mono">{formatLocalTime(journey.actual_departure)}</span>
                        {journey.departure_delay_minutes !== null && <> ({formatDelay(journey.departure_delay_minutes)})</>}
                      </span>
                    )}
                    <span className="text-faint">reported by {live?.provider?.name ?? 'the provider'}</span>
                  </div>
                )}

                {confirmedRow && (
                  <div className="rv-journey-card small">
                    <div className="fw-medium">
                      <MapPin size={13} aria-hidden /> {live.running_status === 'at_station' ? 'Reported at this station' : 'Last reported station'}
                      {live.phase === 'past' && ' (archived)'}
                    </div>
                    <div className="text-muted-rv">
                      {live.last_reported_at ? `${formatLocalTime(live.last_reported_at, true)} IST` : 'Time not reported'} ·{' '}
                      {live.provider?.name ?? 'Provider'}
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
                      {live.location.type === 'reported' ? 'Reported' : live.location.type === 'estimated' ? 'Estimated' : 'Timetable'}{' '}
                      position between <strong>{segmentName(rows, segment.from)}</strong> and <strong>{segmentName(rows, segment.to)}</strong>
                      {live.location.type !== 'reported' && ' — not a GPS position'}
                    </span>
                    <LocationBadge type={live.location.type} />
                  </div>
                )}
                {stop.station && (
                  <Link href={`/stations/${stop.station.code}`} className="rv-journey-link small" aria-label={`Station page for ${name}`}>
                    <ExternalLink size={12} aria-hidden />
                  </Link>
                )}
              </div>
            </li>
          );
        })}
      </ol>
      <p className="small text-faint mt-2 mb-0">
        Times are Indian Standard Time (IST); <sup>+1</sup> marks the following day. Scheduled times: {timetableLabel ?? 'open dataset timetable (about 2016)'}.
      </p>
    </section>
  );
}

function segmentName(rows: TimelineRow[], code: string | null): string {
  return rows.find((r) => r.stop.station?.code === code)?.stop.station?.name ?? code ?? 'the next point';
}
