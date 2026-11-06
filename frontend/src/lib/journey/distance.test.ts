import { describe, expect, it } from 'vitest';
import type { TrainStop } from '@/lib/api/types';
import { liveStatus } from '@/test/journeyFixtures';
import { formatKm, routeDistance } from './distance';

// Due east along 20°N (0.1° of longitude ≈ 10.45 km); official km deliberately differ from the straight line.
const stop = (sequence: number, code: string, lng: number, km: number, isHalt = true): TrainStop => ({
  sequence,
  station: { code, name: `Test ${code}`, latitude: 20, longitude: lng, state: null },
  day: 1,
  arrival_time: '10:00',
  departure_time: '10:02',
  halt_minutes: isHalt ? 2 : 0,
  is_halt: isHalt,
  distance_km: km,
});
const STOPS = [stop(1, 'TAA', 78.0, 0), stop(2, 'TBP', 78.1, 12, false), stop(3, 'TCC', 78.2, 24), stop(4, 'TDD', 78.4, 50)];
const at = (lng: number, overrides = {}) =>
  liveStatus({ location: { type: 'estimated', label: 'Test', latitude: 20, longitude: lng }, segment: null, ...overrides });

describe('routeDistance', () => {
  it('measures covered and remaining km on the official km markers', () => {
    const d = routeDistance(STOPS, at(78.3), null)!;
    expect(d.coveredKm).toBeCloseTo(37, 0); // halfway TCC (24) -> TDD (50)
    expect(d.leftKm).toBeCloseTo(13, 0);
    expect(d.totalKm).toBe(50);
    expect(d.next).toMatchObject({ code: 'TDD' });
    expect(d.next!.km).toBeCloseTo(13, 0);
    expect(d.basis).toBe('estimated');
  });

  it('skips pass-through points when naming the next halt', () => {
    expect(routeDistance(STOPS, at(78.05), null)!.next).toMatchObject({ code: 'TCC' });
  });

  it('has no distances without a position, for other phases, or for an unknown location', () => {
    expect(routeDistance(STOPS, at(78.3, { phase: 'future' }), null)).toBeNull();
    expect(routeDistance(STOPS, liveStatus({ location: { type: 'unknown', label: 'Unknown', latitude: null, longitude: null } }), null)).toBeNull();
    expect(routeDistance(STOPS, liveStatus({ location: { type: 'scheduled', label: 'Test', latitude: null, longitude: null }, running_status: 'running' }), null)).toBeNull();
  });

  it('uses a reported stop at a station when there are no coordinates', () => {
    const live = liveStatus({ location: { type: 'reported', label: 'Test', latitude: null, longitude: null }, running_status: 'at_station', last_station: { code: 'TCC', name: 'Test TCC' } });
    expect(routeDistance(STOPS, live, null)).toMatchObject({ coveredKm: 24, leftKm: 26, next: { code: 'TDD', km: 26 } });
  });

  it('formats km', () => {
    expect([formatKm(0), formatKm(2.46), formatKm(12.6)]).toEqual(['0 km', '2.5 km', '13 km']);
  });
});
