import { describe, expect, it } from 'vitest';
import type { TrainStop } from '@/lib/api/types';
import { buildPack, packModel } from './pack';
import { buildLine, gpsDelayMinutes, locate, measuredSpeedKmh, minutesAtSpeed, passingPoint, placeStops, project, scheduledInstant, timetablePosition, type Fix } from './route';

// Fake route due east along the equator-ish latitude 20°N: 0.1° of longitude ≈ 10.45 km there.
const stop = (sequence: number, code: string, lng: number | null, arrival: string | null, departure: string | null, isHalt = true, day = 1): TrainStop => ({
  sequence,
  station: { code, name: `Test ${code}`, latitude: lng === null ? null : 20, longitude: lng, state: null },
  day,
  arrival_time: arrival,
  departure_time: departure,
  halt_minutes: isHalt ? 2 : 0,
  is_halt: isHalt,
  distance_km: null,
});

const STOPS: TrainStop[] = [
  stop(1, 'TAA', 78.0, null, '10:00'),
  stop(2, 'TBP', 78.1, '10:08', '10:08', false),
  stop(3, 'TCC', 78.2, '10:15', '10:17'),
  stop(4, 'TNC', null, '10:30', '10:31'),
  stop(5, 'TDD', 78.5, '10:45', null),
];
const DATE = '2026-11-05';
const fix = (lng: number, timestamp: number, extra: Partial<Fix> = {}): Fix => ({ lat: 20, lng, accuracy: 20, speed: null, timestamp, ...extra });

describe('route line', () => {
  it('measures cumulative distance and projects points onto it', () => {
    const line = buildLine([
      [78.0, 20],
      [78.5, 20],
    ]);
    expect(line.totalKm).toBeCloseTo(52.3, 0);
    const p = project(line, 20.01, 78.25)!;
    expect(p.alongKm).toBeCloseTo(26.15, 0);
    expect(p.offKm).toBeCloseTo(1.1, 1);
  });

  it('turns IST clock times on a journey day into instants', () => {
    expect(new Date(scheduledInstant(DATE, 1, '10:00')!).toISOString()).toBe('2026-11-05T04:30:00.000Z');
    expect(new Date(scheduledInstant(DATE, 2, '01:15')!).toISOString()).toBe('2026-11-05T19:45:00.000Z');
    expect(scheduledInstant(DATE, 1, null)).toBeNull();
  });

  it('places stops in order and keeps those without coordinates unplaced', () => {
    const line = buildLine([
      [78.0, 20],
      [78.5, 20],
    ]);
    const placed = placeStops(line, STOPS, DATE);
    expect(placed.map((s) => s.alongKm === null)).toEqual([false, false, false, true, false]);
    expect(placed[2].alongKm!).toBeGreaterThan(placed[1].alongKm!);
  });
});

describe('locate', () => {
  const model = packModel(buildPack({ trainNumber: '90001', trainName: 'Test Express', journeyDate: DATE, stops: STOPS, track: null, live: null })!);

  it('finds the previous and next passenger halt, skipping pass-through points', () => {
    const at = locate(model.line, model.stops, fix(78.15, 0), model.offRouteThresholdKm)!;
    expect(at.onRoute).toBe(true);
    expect(at.previousHalt?.code).toBe('TAA');
    expect(at.nextHalt?.code).toBe('TCC');
    expect(at.kmToNext).toBeCloseTo(5.2, 0);
    expect(at.atHalt).toBeNull();
  });

  it('reports being at a halt', () => {
    const at = locate(model.line, model.stops, fix(78.2001, 0), model.offRouteThresholdKm)!;
    expect(at.atHalt?.code).toBe('TCC');
    expect(at.previousHalt?.code).toBe('TCC');
    expect(at.nextHalt?.code).toBe('TDD');
  });

  it('flags a fix far from the route', () => {
    const at = locate(model.line, model.stops, { ...fix(78.2, 0), lat: 20.5 }, model.offRouteThresholdKm)!;
    expect(at.onRoute).toBe(false);
    expect(at.offRouteKm).toBeGreaterThan(50);
  });

  it('prefers the stretch reachable from the previous position on a route that doubles back', () => {
    // Out and back on the same line: the fix at 78.1 matches both legs; a minute after being at km ~95 it must be the return leg.
    const line = buildLine([
      [78.0, 20],
      [78.5, 20],
      [78.0, 20.001],
    ]);
    const at = locate(line, [], fix(78.1, 60_000), 1.5, { alongKm: 90, timestamp: 0 })!;
    expect(at.alongKm).toBeGreaterThan(80);
    const fresh = locate(line, [], fix(78.1, 60_000), 1.5)!;
    expect(fresh.alongKm).toBeLessThan(20);
  });
});

describe('speed and timetable', () => {
  it('uses the device speed, else distance over at least 15 s of fixes', () => {
    expect(measuredSpeedKmh([{ alongKm: 1, timestamp: 0, speed: 20 }])).toBe(72);
    expect(measuredSpeedKmh([{ alongKm: 0, timestamp: 0, speed: null }, { alongKm: 0.1, timestamp: 10_000, speed: null }])).toBeNull();
    expect(measuredSpeedKmh([{ alongKm: 0, timestamp: 0, speed: null }, { alongKm: 1, timestamp: 30_000, speed: null }])).toBeCloseTo(120);
    expect(minutesAtSpeed(10, 60)).toBe(10);
    expect(minutesAtSpeed(10, 5)).toBeNull();
  });

  it('gives the on-time timetable position using halts only', () => {
    const stops = placeStops(buildLine([[78, 20], [78.5, 20]]), STOPS, DATE);
    const at = (hhmm: string) => timetablePosition(stops, scheduledInstant(DATE, 1, hhmm)!);
    expect(at('09:00').state).toBe('not_started');
    expect(at('10:09')).toMatchObject({ state: 'between', previous: { code: 'TAA' }, next: { code: 'TCC' } });
    expect(at('10:16')).toMatchObject({ state: 'at', stop: { code: 'TCC' } });
    expect(at('11:00').state).toBe('finished');
  });
});

describe('buildPack', () => {
  it('prefers track geometry and refuses a route with no coordinates', () => {
    const withTrack = buildPack({ trainNumber: '90001', trainName: 'Test', journeyDate: DATE, stops: STOPS, track: [[78, 20], [78.25, 20.01], [78.5, 20]], live: null })!;
    expect(withTrack.line.source).toBe('track');
    expect(packModel(withTrack).offRouteThresholdKm).toBe(1.5);
    const noCoords = STOPS.map((s) => ({ ...s, station: s.station && { ...s.station, latitude: null, longitude: null } }));
    expect(buildPack({ trainNumber: '90001', trainName: 'Test', journeyDate: DATE, stops: noCoords, track: null, live: null })).toBeNull();
  });
});

describe('passingPoint', () => {
  it('finds the nearest station passed without stopping, never a halt', () => {
    const stops = placeStops(buildLine([[78, 20], [78.5, 20]]), STOPS, DATE);
    // TBP (78.1, pass-through) is ~10.45 km along; TCC (78.2) is a halt.
    expect(passingPoint(stops, 10.2)?.code).toBe('TBP');
    expect(passingPoint(stops, 8)).toBeNull();
    expect(passingPoint(stops, 20.9)).toBeNull();
  });
});

describe('gpsDelayMinutes', () => {
  const stops = placeStops(buildLine([[78, 20], [78.5, 20]]), STOPS, DATE);
  const at = (time: string) => scheduledInstant(DATE, 1, time)!;
  const km = (lng: number) => (lng - 78) * 104.5;

  it('compares the position with the timetable between timed stops', () => {
    // Halfway TCC (dep 10:17) -> TDD (arr 10:45) is due 10:31; TNC has no coordinates and is skipped.
    expect(gpsDelayMinutes(stops, km(78.35), at('10:41'))).toBe(10);
    // Halfway TAA (dep 10:00) -> TBP (passes 10:08), a minute ahead of the timetable.
    expect(gpsDelayMinutes(stops, km(78.05), at('10:03'))).toBe(-1);
  });

  it('counts waiting at a stop as late only after its departure time', () => {
    expect(gpsDelayMinutes(stops, km(78.2), at('10:16'))).toBe(0);
    expect(gpsDelayMinutes(stops, km(78.2), at('10:25'))).toBe(8);
    expect(gpsDelayMinutes(stops, 0, at('09:50'))).toBe(0); // at the origin before departure
  });

  it('has no estimate beyond the timed stops', () => {
    expect(gpsDelayMinutes(stops, km(78.6), at('11:00'))).toBeNull();
  });
});
