import { RAILWAY_TIMEZONE } from './config';
import type { FreshnessState, LocationType, RunningStatus } from './api/types';

export function formatDuration(minutes: number | null | undefined): string {
  if (minutes === null || minutes === undefined) return '—';
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  if (h === 0) return `${m}m`;
  return m === 0 ? `${h}h` : `${h}h ${m}m`;
}

export function formatDelay(minutes: number | null | undefined): string {
  if (minutes === null || minutes === undefined) return 'Not reported';
  if (minutes === 0) return 'On time';
  if (minutes < 0) return `${formatDuration(-minutes)} early`;
  return `${formatDuration(minutes)} late`;
}

export function formatAge(seconds: number | null | undefined): string {
  if (seconds === null || seconds === undefined) return '—';
  if (seconds < 60) return `${seconds}s ago`;
  if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;
  return `${Math.floor(seconds / 86400)} d ago`;
}

/** Format an ISO instant as railway local time (IST), e.g. "14:05". */
export function formatLocalTime(iso: string | null | undefined, withDate = false): string {
  if (!iso) return '—';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '—';
  return new Intl.DateTimeFormat('en-IN', {
    timeZone: RAILWAY_TIMEZONE,
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
    ...(withDate ? { day: 'numeric', month: 'short' } : {}),
  }).format(date);
}

/** Today's date in IST as YYYY-MM-DD. */
export function todayInIndia(now: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: RAILWAY_TIMEZONE }).format(now);
}

export const LOCATION_LABELS: Record<LocationType, { label: string; description: string }> = {
  reported: { label: 'Reported', description: 'Position received from a verified railway data provider.' },
  estimated: {
    label: 'Estimated',
    description: 'Calculated by shifting the timetable by the provider-reported delay. Not a GPS position.',
  },
  scheduled: { label: 'Timetable', description: 'Derived from the timetable assuming on-time running. Not live.' },
  unknown: { label: 'Unknown', description: 'No reliable position is available.' },
};

export const FRESHNESS_LABELS: Record<FreshnessState, string> = {
  fresh: 'Fresh',
  stale: 'Stale',
  expired: 'Outdated',
  not_applicable: 'Timetable',
  unknown: 'Unknown age',
};

export const RUNNING_STATUS_LABELS: Record<RunningStatus, string> = {
  not_started: 'Not started',
  running: 'Running',
  at_station: 'At station',
  completed: 'Reached destination',
  cancelled: 'Cancelled',
  unknown: 'Status unknown',
};

export function formatNumber(n: number): string {
  return new Intl.NumberFormat('en-IN').format(n);
}
