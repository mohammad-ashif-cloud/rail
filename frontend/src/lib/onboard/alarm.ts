import type { PlacedStop } from './route';

/**
 * Destination alarm for the On-board page, evaluated on the device (works offline).
 * The phone's GPS distance decides when there is a recent on-route fix; the timetable is only a labelled backup
 * for when there is none, because a late train would otherwise ring far too early.
 */
export interface DestinationAlarm {
  /** Sequence of the destination halt. */
  sequence: number;
  /** Ring when the GPS position is this close (km along the route). */
  km: number;
  /** Backup without GPS: ring this long before the scheduled arrival. */
  minutesBefore: number;
  timetableBackup: boolean;
  firedAt: string | null;
  /** What made it ring. */
  firedBy?: AlarmTrigger | null;
  /** The passenger pressed Stop. */
  acknowledged?: boolean;
}

export type AlarmTrigger = { basis: 'gps'; remainingKm: number } | { basis: 'timetable'; dueAt: number };

/** An alarm rings from firing until stopped, for at most this long. */
export const RING_FOR_MS = 2 * 60_000;

export const isRinging = (alarm: DestinationAlarm | null | undefined, now: number) =>
  !!alarm?.firedAt && !alarm.acknowledged && now - Date.parse(alarm.firedAt) < RING_FOR_MS;

/** A GPS position older than this no longer counts; the timetable backup takes over. */
export const GPS_FRESH_MS = 5 * 60_000;

export function alarmDue(alarm: DestinationAlarm, stops: PlacedStop[], gps: { alongKm: number; timestamp: number } | null, now: number): AlarmTrigger | null {
  if (alarm.firedAt) return null;
  const destination = stops.find((s) => s.sequence === alarm.sequence);
  if (!destination) return null;

  if (gps && now - gps.timestamp <= GPS_FRESH_MS && destination.alongKm !== null) {
    const remainingKm = destination.alongKm - gps.alongKm;
    return remainingKm <= alarm.km ? { basis: 'gps', remainingKm: Math.max(0, remainingKm) } : null;
  }
  if (!alarm.timetableBackup) return null;
  const dueAt = destination.arrival ?? destination.departure;
  if (dueAt === null) return null;
  return now >= dueAt - alarm.minutesBefore * 60_000 ? { basis: 'timetable', dueAt } : null;
}
