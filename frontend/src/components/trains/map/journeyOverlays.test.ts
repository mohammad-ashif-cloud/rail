import { describe, expect, it } from 'vitest';
import { timelineRows } from '@/lib/journey/timeline';
import { TEST_STOPS, futureStatus, liveStatus, reportedStatus } from '@/test/journeyFixtures';
import { nearestIndex, routeBounds, routeGeoJSON, stopsGeoJSON, trackGeoJSON, trainGeoJSON } from './journeyOverlays';

describe('journey map overlays', () => {
  it('splits the route at the last reported station and marks it confirmed', () => {
    const route = routeGeoJSON(timelineRows(TEST_STOPS, reportedStatus('2026-11-02')));
    expect(route.features.map((f) => [f.properties.part, f.properties.confirmed, f.geometry.coordinates.length])).toEqual([
      ['done', true, 2],
      ['todo', true, 3],
    ]);
  });

  it('draws the whole route as ahead when no progress is known', () => {
    const route = routeGeoJSON(timelineRows(TEST_STOPS, futureStatus('2026-12-01')));
    expect(route.features).toHaveLength(1);
    expect(route.features[0].properties).toEqual({ part: 'todo', confirmed: false, kind: 'approx' });
  });

  it('skips stations without coordinates and keeps origin/destination roles', () => {
    const stops = [...TEST_STOPS];
    stops[1] = { ...stops[1], station: { ...stops[1].station!, latitude: null, longitude: null } };
    const rows = timelineRows(stops, null);
    expect(stopsGeoJSON(rows).features.map((f) => f.properties.code)).toEqual(['TAAA', 'TPAS', 'TCCC']);
    expect(stopsGeoJSON(rows).features[0].properties.role).toBe('origin');
    expect(routeBounds(rows)).toEqual([
      [75, 20],
      [77, 22],
    ]);
  });

  it('places a train marker only for a known position that is not in the future', () => {
    expect(trainGeoJSON(liveStatus()).features).toHaveLength(1);
    expect(trainGeoJSON(futureStatus('2026-12-01')).features).toHaveLength(0);
    expect(trainGeoJSON(liveStatus({ phase: 'future' })).features).toHaveLength(0);
    expect(trainGeoJSON(liveStatus({ location: { type: 'unknown', label: 'x', latitude: 20, longitude: 75 } })).features).toHaveLength(0);
    expect(trainGeoJSON(null).features).toHaveLength(0);
  });

  it('splits provider track geometry at the point nearest the current stop', () => {
    const track: [number, number][] = [[75, 20], [75.4, 20.4], [76.02, 21.01], [76.5, 21.5], [77, 22]];
    expect(nearestIndex(track, [76, 21])).toBe(2);
    // Reported: TBBB (76, 21) is current.
    const split = trackGeoJSON(track, timelineRows(TEST_STOPS, reportedStatus('2026-11-02')));
    expect(split.features.map((f) => [f.properties.part, f.properties.kind, f.geometry.coordinates.length])).toEqual([
      ['done', 'track', 3],
      ['todo', 'track', 3],
    ]);
    // Nothing known: the whole track is ahead.
    const ahead = trackGeoJSON(track, timelineRows(TEST_STOPS, futureStatus('2026-12-01')));
    expect(ahead.features).toHaveLength(1);
    expect(ahead.features[0].properties).toEqual({ part: 'todo', confirmed: false, kind: 'track' });
  });
});
