import { describe, expect, it } from 'vitest';
import { NEARBY_MIX, nearbyTrain } from '@/test/journeyFixtures';
import { distanceText, filterNearby, groupNearby, markerStyle, positionText, relativeLabel } from './nearby';

describe('nearby trains presentation', () => {
  it('groups by relative position, with approaching opposite trains first', () => {
    const passed = nearbyTrain('90006', { direction: 'opposite', relative_position: 'opposite', approaching: false });
    const g = groupNearby([...NEARBY_MIX, passed, nearbyTrain('90007', { relative_position: 'level' })]);
    expect(g.ahead.map((t) => t.number)).toEqual(['90002', '90007']);
    expect(g.behind.map((t) => t.number)).toEqual(['90003']);
    expect(g.opposite.map((t) => t.number)).toEqual(['90004', '90006']);
    expect(g.unknown.map((t) => t.number)).toEqual(['90005']);
  });

  it('filters by direction and position source', () => {
    expect(filterNearby(NEARBY_MIX, 'ahead', 'all').map((t) => t.number)).toEqual(['90002']);
    expect(filterNearby(NEARBY_MIX, 'all', 'scheduled').map((t) => t.number)).toEqual(['90003']);
    expect(filterNearby(NEARBY_MIX, 'all', 'reported')).toEqual([]);
  });

  it('only states a distance when the API gave one (both positions from the provider)', () => {
    expect(distanceText(NEARBY_MIX[0])).toBe('About 25 km ahead along the route');
    expect(distanceText(NEARBY_MIX[1])).toBeNull();
    expect(distanceText(NEARBY_MIX[2])).toBe('About 30 km away, approaching along the route');
  });

  it('describes positions and labels without inventing anything', () => {
    expect(positionText(NEARBY_MIX[0])).toBe('Between Test Station TBBB and Test Station TCCC');
    expect(positionText(NEARBY_MIX[3])).toBe('No current position');
    expect(relativeLabel(NEARBY_MIX[3])).toBe('Position unavailable');
    expect(markerStyle('estimated')).toBe('solid');
    expect(markerStyle('scheduled')).toBe('hollow');
    expect(markerStyle('reported', true)).toBe('hollow'); // demo is never shown as live
  });
});
