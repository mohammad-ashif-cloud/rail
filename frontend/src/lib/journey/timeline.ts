import type { JourneyStop, LiveStatus, TimelineBasis, TrainStop } from '@/lib/api/types';
import { RAILWAY_TIMEZONE } from '@/lib/config';

/**
 * Display rules for the journey timeline and route map. Pure, so the accuracy rules are unit tested:
 * only provider-confirmed stops are shown as passed (green) or current (amber); timetable and estimated
 * progress get their own, visibly weaker style and never a check mark.
 */

export type DisplayState =
  | 'passed' // confirmed by the provider
  | 'current' // last station the provider reported
  | 'due-passed' // timetable/estimate says it should have passed: NOT confirmed
  | 'due-current' // timetable/estimate position: NOT confirmed
  | 'upcoming'
  | 'scheduled'; // no running data for this date

export interface TimelineRow {
  index: number;
  stop: TrainStop;
  /** Null while no status for the selected date is loaded. */
  journey: JourneyStop | null;
  display: DisplayState;
}

export function displayState(journey: JourneyStop | null, basis: TimelineBasis | null): DisplayState {
  if (!journey || !basis || basis === 'none') return 'scheduled';
  switch (journey.state) {
    case 'passed':
      return journey.confirmed ? 'passed' : 'due-passed';
    case 'current':
      return journey.confirmed ? 'current' : 'due-current';
    case 'upcoming':
      return 'upcoming';
    default:
      return 'scheduled';
  }
}

/** Route stops joined to the selected date's journey stops (by sequence). */
export function timelineRows(stops: TrainStop[], live: LiveStatus | null): TimelineRow[] {
  const bySequence = new Map((live?.stops ?? []).map((s) => [`${s.sequence}|${s.station_code ?? ''}`, s]));
  const basis = live?.timeline_basis ?? null;
  return stops.map((stop, index) => {
    const journey = bySequence.get(`${stop.sequence}|${stop.station?.code ?? ''}`) ?? null;
    return { index, stop, journey, display: displayState(journey, basis) };
  });
}

/** Index of the current (or due-current) stop, or -1. */
export function currentIndex(rows: TimelineRow[]): number {
  return rows.findIndex((r) => r.display === 'current' || r.display === 'due-current');
}

/**
 * Rows shown by default: halts, plus whatever is needed to show where the train is (the current point
 * and the far end of its segment), even when those are pass-through timing points.
 */
export function visibleRows(rows: TimelineRow[], showAll: boolean, segmentTo: string | null): TimelineRow[] {
  if (showAll) return rows;
  const current = currentIndex(rows);
  return rows.filter(
    (r) =>
      r.stop.is_halt ||
      r.index === current ||
      (current >= 0 && r.index === current + 1 && segmentTo !== null && r.stop.station?.code === segmentTo),
  );
}

const timeFormat = new Intl.DateTimeFormat('en-IN', { timeZone: RAILWAY_TIMEZONE, hour: '2-digit', minute: '2-digit', hour12: false });
const dateFormat = new Intl.DateTimeFormat('en-CA', { timeZone: RAILWAY_TIMEZONE });

/** "14:05" in IST, with the day after the journey date as "+1" etc. Null when there is no time. */
export function clock(iso: string | null, journeyDate: string): { time: string; dayOffset: number } | null {
  if (!iso) return null;
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return null;
  const day = dateFormat.format(d);
  const offset = Math.round((Date.parse(`${day}T00:00:00Z`) - Date.parse(`${journeyDate}T00:00:00Z`)) / 86_400_000);
  return { time: timeFormat.format(d), dayOffset: offset };
}

/** Text for the progress bar heading; null = do not show a percentage at all. */
export function progressLabel(live: LiveStatus): string | null {
  if (live.progress.percent === null) return null;
  switch (live.progress.basis) {
    case 'route_distance':
      return 'Route progress to the last reported station';
    case 'estimated':
      return 'Estimated progress (timetable shifted by the reported delay)';
    case 'timetable':
      return 'Timetable progress';
    default:
      return null;
  }
}

/** Short explanation of what the station states rest on. */
export function basisDescription(live: LiveStatus): string {
  switch (live.timeline_basis) {
    case 'reported':
      return live.phase === 'past'
        ? 'Archived provider observations for this date. Green stations were confirmed by the provider.'
        : 'Confirmed by provider reports. Green stations were reported as reached.';
    case 'estimated':
      return 'Estimated from the reported delay. Stations are not confirmed as passed.';
    case 'timetable':
      return 'Timetable progress assuming on-time running. Stations are not confirmed as passed.';
    default:
      return live.phase === 'future'
        ? 'Scheduled timetable for this date. The journey has not run yet.'
        : live.phase === 'past'
          ? 'Historical timetable only: no running data was archived for this date, so no station is shown as passed.'
          : 'Timetable only: no running data is available.';
  }
}

/**
 * Scheduled times for a row: from the selected date's journey status (true calendar dates, midnight
 * crossings resolved by the backend), or from the route's clock times and day numbers while it loads.
 */
export function scheduledTimes(
  row: TimelineRow,
  journeyDate: string,
): { arrival: { time: string; dayOffset: number } | null; departure: { time: string; dayOffset: number } | null } {
  if (row.journey) {
    return { arrival: clock(row.journey.scheduled_arrival, journeyDate), departure: clock(row.journey.scheduled_departure, journeyDate) };
  }
  const offset = Math.max(0, row.stop.day - 1);
  return {
    arrival: row.stop.arrival_time ? { time: row.stop.arrival_time, dayOffset: offset } : null,
    departure: row.stop.departure_time ? { time: row.stop.departure_time, dayOffset: offset } : null,
  };
}
