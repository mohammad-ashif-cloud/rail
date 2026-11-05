import { describe, expect, it } from 'vitest';
import type { TrainStop } from '@/lib/api/types';
import type { Cell } from '@/lib/native/cells';
import { estimateFromCells, MAX_ESTIMATE_RANGE_KM, placeCells, type PackCell } from './cells';
import { buildLine, placeStops } from './route';

// Fake line due east at 20°N: 0.1° of longitude ≈ 10.45 km. Halts every 0.1° from TAA (km 0) to TFF (km ~52).
const stop = (sequence: number, code: string, lng: number): TrainStop => ({
  sequence,
  station: { code, name: `Test ${code}`, latitude: 20, longitude: lng, state: null },
  day: 1,
  arrival_time: null,
  departure_time: null,
  halt_minutes: 2,
  is_halt: true,
  distance_km: null,
});
const LINE = buildLine([
  [78.0, 20],
  [78.5, 20],
]);
const STOPS = placeStops(LINE, [stop(1, 'TAA', 78.0), stop(2, 'TBB', 78.1), stop(3, 'TCC', 78.2), stop(4, 'TDD', 78.3), stop(5, 'TEE', 78.4), stop(6, 'TFF', 78.5)], '2026-11-05');

const packCell = (cid: number, lng: number, extra: Partial<PackCell> = {}): PackCell => ({
  radio: 'lte',
  mcc: 999,
  mnc: 99,
  area: 9001,
  cid,
  latitude: 20,
  longitude: lng,
  range_km: 2,
  samples: 10,
  ...extra,
});
const seen = (cid: number, registered = false): Cell => ({ radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid, registered });

describe('placeCells', () => {
  it('places saved cells on the line and drops those beside another line', () => {
    const placed = placeCells(LINE, [packCell(1, 78.25), packCell(2, 78.25, { latitude: 20.5 })], 1.5);
    expect([...placed.keys()]).toEqual(['lte:999:99:9001:1']);
    expect(placed.get('lte:999:99:9001:1')!.alongKm).toBeCloseTo(26.1, 0);
  });

  it('handles packs saved without cells', () => {
    expect(placeCells(LINE, undefined, 1.5).size).toBe(0);
  });
});

describe('estimateFromCells', () => {
  const placed = placeCells(LINE, [packCell(1, 78.25), packCell(2, 78.27), packCell(3, 78.45, { range_km: 3 })], 1.5);

  it('gives nothing when no seen cell is known on this route', () => {
    expect(estimateFromCells(placed, STOPS, [seen(77, true)], 0)).toBeNull();
    expect(estimateFromCells(placed, STOPS, [], 0)).toBeNull();
  });

  it('places the train between the halts that bound the range, favouring the connected cell', () => {
    const e = estimateFromCells(placed, STOPS, [seen(1, true), seen(2), seen(77)], 1_000)!;
    // Connected cell at km ~26.1 weighs 3x the neighbour at km ~28.2.
    expect(e.alongKm).toBeCloseTo(26.65, 1);
    expect(e.rangeKm).toBeCloseTo(3.6, 1);
    expect([e.passed, e.near, e.ahead].map((s) => s?.code ?? null)).toEqual(['TCC', null, 'TDD']);
    expect([e.matched, e.seen, e.timestamp]).toEqual([2, 3, 1_000]);
  });

  it('reports a halt inside the range as near', () => {
    const e = estimateFromCells(placeCells(LINE, [packCell(9, 78.3)], 1.5), STOPS, [seen(9, true)], 0)!;
    expect([e.passed, e.near, e.ahead].map((s) => s?.code ?? null)).toEqual(['TCC', 'TDD', 'TEE']);
  });

  it('widens the range when cells disagree, and gives up when it is too wide', () => {
    const wide = estimateFromCells(placed, STOPS, [seen(1, true), seen(3)], 0)!;
    expect(wide.rangeKm).toBeGreaterThan(10);
    const apart = placeCells(LINE, [packCell(1, 78.0), packCell(2, 78.5)], 1.5);
    expect(estimateFromCells(apart, STOPS, [seen(1), seen(2)], 0)).toBeNull();
    expect(MAX_ESTIMATE_RANGE_KM).toBe(25);
  });
});
