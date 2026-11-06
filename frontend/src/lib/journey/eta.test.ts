import { describe, expect, it } from 'vitest';
import type { Punctuality } from '@/lib/api/types';
import { liveStatus, reportedStatus } from '@/test/journeyFixtures';
import { expectedArrival, reportedDelay, usualDelays } from './eta';

const usual = new Map([['TCCC', 14.6]]);

describe('expected times', () => {
  it('shifts by the current delay first, else by the usual delay', () => {
    expect(expectedArrival('2026-11-02T12:10:00+05:30', 'TCCC', 25, usual)).toEqual({ iso: '2026-11-02T07:05:00.000Z', minutes: 25, basis: 'current' });
    expect(expectedArrival('2026-11-02T12:10:00+05:30', 'TCCC', null, usual)).toEqual({ iso: '2026-11-02T06:55:00.000Z', minutes: 15, basis: 'usual' });
  });

  it('adds nothing when the time would not move', () => {
    expect(expectedArrival('2026-11-02T12:10:00+05:30', 'TCCC', 0, usual)).toBeNull(); // on time now: not the usual delay
    expect(expectedArrival('2026-11-02T12:10:00+05:30', 'TBBB', null, usual)).toBeNull();
    expect(expectedArrival(null, 'TCCC', 25, usual)).toBeNull();
  });

  it('uses only a delay the railway reported for a running journey', () => {
    expect(reportedDelay(reportedStatus('2026-11-02'))).toBe(10);
    expect(reportedDelay({ ...reportedStatus('2026-11-02'), phase: 'past' })).toBeNull();
    expect(reportedDelay({ ...reportedStatus('2026-11-02'), provider: { key: 'demo', name: 'Demo', is_demo: true } })).toBeNull();
    expect(reportedDelay(liveStatus({ delay_minutes: 5 }))).toBeNull(); // timetable only, no provider
  });

  it('reads average arrival delays by station', () => {
    const p = {
      stations: [
        { code: 'TBBB', average_arrival_delay_minutes: 4 },
        { code: 'TCCC', average_arrival_delay_minutes: null },
        { code: null, average_arrival_delay_minutes: 9 },
      ],
    } as unknown as Punctuality;
    expect([...usualDelays(p)]).toEqual([['TBBB', 4]]);
    expect(usualDelays(null).size).toBe(0);
  });
});
