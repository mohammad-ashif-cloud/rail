import { describe, expect, it } from 'vitest';
import { cellFixture } from '@/test/cellFixtures';
import { cellsGeoJSON, filterParams, formatRange, operatorLabel, rangeCircle } from './cells';

describe('cell presentation helpers', () => {
  it('never invents an operator name: MCC/MNC unless a verified mapping came from the API', () => {
    expect(operatorLabel(cellFixture())).toBe('MCC 404 · MNC 99');
    expect(operatorLabel(cellFixture({ operator: { name: 'Test Operator', reference: 'https://example.test' } }))).toBe('Test Operator');
  });

  it('turns filters into the comma-list query parameters the API accepts', () => {
    expect(filterParams({ radios: [], operator: null, qualities: [] })).toEqual({});
    expect(filterParams({ radios: ['LTE', 'NR'], operator: '404-99', qualities: ['high', 'low'] })).toEqual({
      radio: 'LTE,NR',
      mcc: '404',
      mnc: '99',
      quality: 'high,low',
    });
  });

  it('uses the stored coordinates unchanged for markers', () => {
    const fc = cellsGeoJSON([cellFixture({ id: 7, latitude: 28.61391, longitude: 77.20902, radio_type: 'UMTS', quality: 'low', sample_count: null })]);
    expect(fc.features[0].geometry.coordinates).toEqual([77.20902, 28.61391]);
    expect(fc.features[0].properties).toEqual({ id: 7, radio: 'UMTS', quality: 'low', samples: 0, coarse: false });
  });

  it('draws the estimated range as a closed ring of the right size', () => {
    const ring = rangeCircle(77.2, 28.6, 1000).geometry.coordinates[0];
    expect(ring[0]).toEqual(ring[ring.length - 1]);
    const north = Math.max(...ring.map(([, lat]) => lat));
    expect((north - 28.6) * 110_574).toBeCloseTo(1000, 0);
  });

  it('describes ranges as approximate and says when they are missing', () => {
    expect(formatRange(null)).toBe('Not reported');
    expect(formatRange(800)).toBe('about 800 m');
    expect(formatRange(2500)).toBe('about 2.5 km');
    expect(formatRange(25000)).toBe('about 25 km');
  });
});
