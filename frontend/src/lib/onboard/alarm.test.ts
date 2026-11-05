import { describe, expect, it } from 'vitest';
import { alarmDue, type DestinationAlarm } from './alarm';
import type { PlacedStop } from './route';

const T0 = Date.UTC(2026, 10, 5, 4, 30);
const STOPS: PlacedStop[] = [
  { sequence: 1, code: 'TAA', name: 'Test A', isHalt: true, alongKm: 0, arrival: null, departure: T0 },
  { sequence: 3, code: 'TCC', name: 'Test C', isHalt: true, alongKm: 50, arrival: T0 + 60 * 60_000, departure: T0 + 62 * 60_000 },
];
const alarm = (over: Partial<DestinationAlarm> = {}): DestinationAlarm => ({ sequence: 3, km: 10, minutesBefore: 15, timetableBackup: true, firedAt: null, ...over });

describe('destination alarm', () => {
  it('rings by GPS distance and ignores the timetable while GPS is recent', () => {
    const now = T0 + 70 * 60_000; // timetable says it is overdue: a late train must not ring on that
    expect(alarmDue(alarm(), STOPS, { alongKm: 30, timestamp: now - 10_000 }, now)).toBeNull();
    expect(alarmDue(alarm(), STOPS, { alongKm: 41, timestamp: now - 10_000 }, now)).toEqual({ basis: 'gps', remainingKm: 9 });
    expect(alarmDue(alarm(), STOPS, { alongKm: 55, timestamp: now }, now)).toEqual({ basis: 'gps', remainingKm: 0 });
  });

  it('falls back to the timetable when the last fix is old, only if allowed', () => {
    const now = T0 + 46 * 60_000;
    const staleGps = { alongKm: 20, timestamp: now - 6 * 60_000 };
    expect(alarmDue(alarm(), STOPS, staleGps, now)).toEqual({ basis: 'timetable', dueAt: T0 + 60 * 60_000 });
    expect(alarmDue(alarm(), STOPS, null, T0 + 44 * 60_000)).toBeNull();
    expect(alarmDue(alarm({ timetableBackup: false }), STOPS, null, now)).toBeNull();
  });

  it('never rings twice or for an unknown stop', () => {
    expect(alarmDue(alarm({ firedAt: '2026-11-05T05:00:00Z' }), STOPS, { alongKm: 49, timestamp: T0 }, T0)).toBeNull();
    expect(alarmDue(alarm({ sequence: 99 }), STOPS, { alongKm: 49, timestamp: T0 }, T0)).toBeNull();
  });
});
