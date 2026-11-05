import { describe, expect, it } from 'vitest';
import type { RadarNetwork, RadarTrain, TrainStop } from '@/lib/api/types';
import {
  CLUSTER_MAX_ZOOM,
  boundsOf,
  connectionsGeoJSON,
  isJunctionName,
  outlineGeoJSON,
  routeGeoJSON,
  stationsGeoJSON,
  trainIconSize,
  trainsGeoJSON,
} from './overlays';
import { BASE_SOURCE, CORRIDOR_LAYERS, railverseStyle } from './railverseStyle';

const network: RadarNetwork = {
  stations: [
    ['TAAA', 'TEST ALPHA JN', 20, 75],
    ['TBBB', 'TEST BRAVO', 21, 76],
    ['TCCC', 'TEST CHARLIE JUNCTION', 22, 77],
  ],
  station_traffic: [50, 3],
  edges: [
    [0, 1, 12],
    [1, 2, 4],
    [1, 9, 1], // dangling index: skipped
  ],
  notes: [],
  source: 'test',
};

describe('map overlays', () => {
  it('recognises junctions by the Indian Railways naming convention', () => {
    expect(isJunctionName('TEST ALPHA JN')).toBe(true);
    expect(isJunctionName('Test Alpha Jn.')).toBe(true);
    expect(isJunctionName('TEST CHARLIE JUNCTION')).toBe(true);
    expect(isJunctionName('TEST JNANA NAGAR')).toBe(false);
    expect(isJunctionName('TEST BRAVO')).toBe(false);
  });

  it('builds station points in [lng, lat] order with traffic and junction flags', () => {
    const fc = stationsGeoJSON(network);
    expect(fc.features).toHaveLength(3);
    expect(fc.features[0].geometry.coordinates).toEqual([75, 20]);
    expect(fc.features[0].properties).toEqual({ code: 'TAAA', name: 'TEST ALPHA JN', traffic: 50, junction: true });
    expect(fc.features[2].properties.traffic).toBe(0);
  });

  it('builds timetable connections and skips invalid edges', () => {
    const fc = connectionsGeoJSON(network);
    expect(fc.features).toHaveLength(2);
    expect(fc.features[0].geometry.coordinates).toEqual([
      [75, 20],
      [76, 21],
    ]);
    expect(fc.features[0].properties.services).toBe(12);
  });

  it('converts flat outline rings to lines', () => {
    const f = outlineGeoJSON({ rings: [[75, 20, 76, 21, 77, 22]] });
    expect(f.geometry.coordinates).toEqual([
      [
        [75, 20],
        [76, 21],
        [77, 22],
      ],
    ]);
  });

  it('draws the route through mapped stops and marks halts only', () => {
    const stop = (code: string, lat: number | null, isHalt: boolean) =>
      ({ station: { code, name: `Test ${code}`, latitude: lat, longitude: lat === null ? null : lat + 55 }, is_halt: isHalt }) as unknown as TrainStop;
    const { line, halts } = routeGeoJSON([stop('TAAA', 20, true), stop('TPAS', 20.5, false), stop('TXXX', null, true), stop('TCCC', 21, true)]);
    expect(line.geometry.coordinates).toEqual([
      [75, 20],
      [75.5, 20.5],
      [76, 21],
    ]);
    expect(halts.features.map((f) => f.properties.code)).toEqual(['TAAA', 'TCCC']);
  });

  it('puts the selected train in its own feature set with a category × position sprite', () => {
    const train = (n: string, demo: boolean, extra: Partial<RadarTrain> = {}) =>
      ({ train_number: n, name: 'Test Express', latitude: 20, longitude: 75, location_type: 'estimated', is_demo: demo, ...extra }) as RadarTrain;
    const { others, selected } = trainsGeoJSON(
      [train('90001', false, { category: 'rajdhani' }), train('90002', true, { category: 'superfast', location_type: 'scheduled' })],
      '90002',
    );
    expect(others.features.map((f) => f.properties.number)).toEqual(['90001']);
    expect(selected.features).toHaveLength(1);
    const [a, b] = [others.features[0].properties, selected.features[0].properties];
    expect(a).toMatchObject({ selected: false, category: 'rajdhani', location_type: 'estimated', icon: 'rv-train:rajdhani:estimated', rank: 2 });
    expect(b).toMatchObject({ selected: true, is_demo: true, category: 'superfast', icon: 'rv-train:superfast:scheduled:sel', rank: 1 });
  });

  it('treats a missing or unrecognised category as unknown', () => {
    const base = { name: 'Test Local', latitude: 20, longitude: 75, location_type: 'reported', is_demo: false };
    const { others } = trainsGeoJSON(
      [
        { ...base, train_number: '90003' } as RadarTrain,
        { ...base, train_number: '90004', category: 'maglev' } as unknown as RadarTrain,
      ],
      null,
    );
    expect(others.features.map((f) => f.properties.category)).toEqual(['unknown', 'unknown']);
    expect(others.features[0].properties.icon).toBe('rv-train:unknown:reported');
  });

  it('grows train icons with zoom and enlarges the selected one', () => {
    const base = trainIconSize(1) as unknown as [string, unknown, unknown, ...number[]];
    const selected = trainIconSize(1.4) as unknown as [string, unknown, unknown, ...number[]];
    const scales = base.slice(3).filter((_, i) => i % 2 === 1) as number[];
    expect(scales).toEqual([...scales].sort((a, b) => a - b));
    expect(base.slice(3).filter((_, i) => i % 2 === 0)).toEqual([3, 6, 9, 12]);
    expect((selected[4] as number) / (base[4] as number)).toBeCloseTo(1.4, 2);
    // Trains separate before train-number labels appear (zoom 6.5).
    expect(CLUSTER_MAX_ZOOM).toBeLessThan(6.5);
  });

  it('builds a large train set quickly', () => {
    const many = Array.from(
      { length: 5000 },
      (_, i) => ({ train_number: `9${i}`, name: 'Test', latitude: 20 + i / 1000, longitude: 75, location_type: 'reported', is_demo: false }) as RadarTrain,
    );
    const start = performance.now();
    const { others, selected } = trainsGeoJSON(many, '92500');
    expect(performance.now() - start).toBeLessThan(250);
    expect(others.features).toHaveLength(4999);
    expect(selected.features[0].properties.number).toBe('92500');
  });

  it('computes bounds', () => {
    expect(boundsOf([])).toBeNull();
    expect(
      boundsOf([
        [75, 20],
        [77, 19],
        [76, 22],
      ]),
    ).toEqual([
      [75, 19],
      [77, 22],
    ]);
  });
});

describe('railverse map style', () => {
  const style = railverseStyle();
  const layer = (id: string) => style.layers.find((l) => l.id === id) as unknown as { filter: unknown };

  it('uses the globe projection and the configured vector tiles with attribution', () => {
    expect(style.projection).toEqual({ type: 'globe' });
    const source = style.sources[BASE_SOURCE] as { url: string; attribution: string };
    expect(source.url).toMatch(/^https:\/\//);
    expect(source.attribution).toContain('OpenStreetMap');
  });

  it('hides disputed and claimed boundaries from the tiles', () => {
    const country = JSON.stringify(layer('base-boundary-country').filter);
    expect(country).toContain('"disputed"');
    expect(country).toContain('"claimed_by"');
    expect(JSON.stringify(layer('base-boundary-state').filter)).toContain('"disputed"');
  });

  it('defines every rail corridor layer', () => {
    for (const id of CORRIDOR_LAYERS) expect(style.layers.some((l) => l.id === id)).toBe(true);
  });
});
