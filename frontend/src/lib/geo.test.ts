import { describe, expect, it } from 'vitest';
import { arcPoints, distanceKm, latLngToVector, vectorToLatLng } from './geo';

describe('geo helpers', () => {
  it('round-trips coordinates through the sphere', () => {
    for (const [lat, lng] of [
      [28.64, 77.22],
      [8.49, 76.95],
      [-33.9, 151.2],
      [0, -120],
    ]) {
      const [x, y, z] = latLngToVector(lat, lng, 1.5);
      expect(Math.hypot(x, y, z)).toBeCloseTo(1.5, 6);
      const back = vectorToLatLng(x, y, z);
      expect(back.lat).toBeCloseTo(lat, 6);
      expect(back.lng).toBeCloseTo(lng, 6);
    }
  });

  it('computes great-circle distances', () => {
    // New Delhi to Mumbai Central is roughly 1,150 km in a straight line.
    expect(distanceKm(28.6423, 77.22, 18.9696, 72.8194)).toBeGreaterThan(1100);
    expect(distanceKm(28.6423, 77.22, 18.9696, 72.8194)).toBeLessThan(1200);
  });

  it('subdivides long arcs so they stay above the globe', () => {
    const pts = arcPoints(28.64, 77.22, 18.97, 72.82, 1.003, 150);
    expect(pts.length / 3).toBeGreaterThan(8);
    for (let i = 0; i < pts.length; i += 3) {
      expect(Math.hypot(pts[i], pts[i + 1], pts[i + 2])).toBeCloseTo(1.003, 6);
    }
  });
});
