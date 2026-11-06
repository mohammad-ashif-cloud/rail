import type { LiveStatus, Punctuality } from '@/lib/api/types';

/**
 * Expected times shown next to the timetable. Each one says what it rests on:
 * - `reported`: scheduled time plus the delay the railway reported (only while the journey is running);
 * - `gps`: scheduled time plus the delay measured by the passenger's GPS against the timetable (on board);
 * - `usual`: scheduled time plus the station's average arrival delay over recent runs.
 * None of them is a forecast from the railway.
 */
/** A current delay estimate for the whole journey ahead. */
export interface Delay {
  minutes: number;
  basis: 'reported' | 'gps';
}

/** Station code -> average arrival delay (minutes) over recent runs. */
export function usualDelays(punctuality: Punctuality | null): Map<string, number> {
  const map = new Map<string, number>();
  for (const s of punctuality?.stations ?? []) {
    if (s.code && s.average_arrival_delay_minutes !== null) map.set(s.code, s.average_arrival_delay_minutes);
  }
  return map;
}

/** The delay the railway reported for a journey in progress; null for demo data, other phases or no report. */
export function reportedDelay(live: LiveStatus | null): number | null {
  if (!live || live.phase !== 'current' || !live.provider || live.provider.is_demo) return null;
  return live.delay_minutes;
}

export const shiftIso = (iso: string, minutes: number) => new Date(Date.parse(iso) + minutes * 60_000).toISOString();

/**
 * Expected arrival at an upcoming stop: shifted by the current delay when there is one, else by the station's usual
 * delay. Null when neither moves the time by at least a minute (the scheduled time already says it).
 */
export function expectedArrival(
  scheduledIso: string | null,
  code: string | null,
  delay: number | null,
  usual: Map<string, number>,
): { iso: string; minutes: number; basis: 'current' | 'usual' } | null {
  if (!scheduledIso) return null;
  if (delay !== null) return Math.abs(delay) >= 1 ? { iso: shiftIso(scheduledIso, delay), minutes: delay, basis: 'current' } : null;
  const avg = code ? usual.get(code) : undefined;
  return avg !== undefined && Math.round(avg) >= 1 ? { iso: shiftIso(scheduledIso, Math.round(avg)), minutes: Math.round(avg), basis: 'usual' } : null;
}
