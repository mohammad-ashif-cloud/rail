import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import type { Cell } from '@/lib/native/cells';
import type { Fix } from '@/lib/onboard/route';

let emitFix: ((fix: Fix) => void) | null = null;
vi.mock('@/lib/native/location', () => ({
  watchLocation: (onFix: (fix: Fix) => void) => {
    emitFix = onFix;
    return Promise.resolve(() => undefined);
  },
}));
const scanCells = vi.fn<() => Promise<Cell[]>>();
vi.mock('@/lib/native/cells', () => ({ scanCells: () => scanCells() }));

const { useOnboardTracking, GPS_GRACE_MS } = await import('./useOnboardTracking');
const { buildPack, packModel } = await import('@/lib/onboard/pack');

const stop = (sequence: number, code: string, lng: number) => ({
  sequence,
  station: { code, name: `Test ${code}`, latitude: 20, longitude: lng, state: null },
  day: 1,
  arrival_time: null,
  departure_time: null,
  halt_minutes: 2,
  is_halt: true,
  distance_km: null,
});
const pack = buildPack({
  trainNumber: '90001',
  trainName: 'Test Express',
  journeyDate: '2026-11-05',
  stops: [stop(1, 'TAA', 78.0), stop(2, 'TBB', 78.2), stop(3, 'TCC', 78.4)],
  track: null,
  live: null,
  cells: [{ radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid: 1, latitude: 20, longitude: 78.1, range_km: 2, samples: 10 }],
})!;
const connected: Cell = { radio: 'lte', mcc: 999, mnc: 99, area: 9001, cid: 1, registered: true };

describe('useOnboardTracking mobile network fallback', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    scanCells.mockReset().mockResolvedValue([connected]);
  });
  afterEach(() => vi.useRealTimers());

  it('estimates from cells after a minute without GPS and drops it when GPS returns', async () => {
    const model = packModel(pack);
    const { result } = renderHook(() => useOnboardTracking(model));
    await act(async () => result.current.start());

    await act(async () => vi.advanceTimersByTimeAsync(GPS_GRACE_MS - 5_000));
    expect(scanCells).not.toHaveBeenCalled();
    expect(result.current.network).toBeNull();

    await act(async () => vi.advanceTimersByTimeAsync(10_000));
    expect(scanCells).toHaveBeenCalled();
    expect(result.current.network).toMatchObject({ matched: 1, passed: { code: 'TAA' }, near: null, ahead: { code: 'TBB' } });
    // The GPS reading stays empty: nothing GPS-based is derived from the estimate.
    expect(result.current.reading).toBeNull();

    act(() => emitFix!({ lat: 20, lng: 78.15, accuracy: 10, speed: null, timestamp: Date.now() }));
    expect(result.current.network).toBeNull();
    expect(result.current.reading?.located?.onRoute).toBe(true);

    act(() => result.current.stop());
    expect(result.current.network).toBeNull();
  });

  it('keeps waiting for GPS while fixes are accurate, even off the route, but not while they are too inaccurate', async () => {
    const model = packModel(pack);
    const { result } = renderHook(() => useOnboardTracking(model));
    await act(async () => result.current.start());
    for (let i = 0; i < 6; i++) {
      // 100 km off the route: the passenger is probably not on this train.
      act(() => emitFix!({ lat: 21, lng: 78.1, accuracy: 10, speed: null, timestamp: Date.now() }));
      await act(async () => vi.advanceTimersByTimeAsync(20_000));
    }
    expect(result.current.network).toBeNull();

    for (let i = 0; i < 4; i++) {
      // Closed AC coach: fixes arrive, but too vague to place.
      act(() => emitFix!({ lat: 20, lng: 78.1, accuracy: 5_000, speed: null, timestamp: Date.now() }));
      await act(async () => vi.advanceTimersByTimeAsync(20_000));
    }
    expect(result.current.network).toMatchObject({ matched: 1 });
  });

  it('never scans without saved cells', async () => {
    const model = packModel({ ...pack, cells: null });
    const { result } = renderHook(() => useOnboardTracking(model));
    await act(async () => result.current.start());
    await act(async () => vi.advanceTimersByTimeAsync(GPS_GRACE_MS * 3));
    expect(scanCells).not.toHaveBeenCalled();
    expect(result.current.network).toBeNull();
  });
});
