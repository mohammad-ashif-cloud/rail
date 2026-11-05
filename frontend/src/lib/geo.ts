/** Globe radius in scene units. Layers sit at small offsets above it. */
export const GLOBE_RADIUS = 1;

export const INDIA_CENTER = { lat: 22.6, lng: 80.2 } as const;

/**
 * Default camera. Desktop: India sits right of centre, clear of the left side panel.
 * Narrow screens: India sits in the upper half, clear of the bottom sheet.
 */
export function homeView(viewportWidth: number): { lat: number; lng: number; distance: number; zoom: number } {
  return viewportWidth < 768
    ? { lat: INDIA_CENTER.lat - 11, lng: INDIA_CENTER.lng, distance: 2.6, zoom: 2.9 }
    : { lat: INDIA_CENTER.lat - 3, lng: INDIA_CENTER.lng - 9, distance: 1.95, zoom: 3.8 };
}

const DEG = Math.PI / 180;
const EARTH_KM = 6371;

/** Geographic coordinates → position on a sphere (Y up). */
export function latLngToVector(lat: number, lng: number, radius = GLOBE_RADIUS): [number, number, number] {
  const phi = (90 - lat) * DEG;
  const theta = (lng + 180) * DEG;
  return [-radius * Math.sin(phi) * Math.cos(theta), radius * Math.cos(phi), radius * Math.sin(phi) * Math.sin(theta)];
}

/** Inverse of latLngToVector for a point on (or projected onto) the sphere. */
export function vectorToLatLng(x: number, y: number, z: number): { lat: number; lng: number } {
  const r = Math.hypot(x, y, z) || 1;
  const lat = 90 - Math.acos(y / r) / DEG;
  let lng = Math.atan2(z, -x) / DEG - 180;
  if (lng < -180) lng += 360;
  return { lat, lng };
}

export function distanceKm(lat1: number, lng1: number, lat2: number, lng2: number): number {
  const dLat = (lat2 - lat1) * DEG;
  const dLng = (lng2 - lng1) * DEG;
  const a = Math.sin(dLat / 2) ** 2 + Math.cos(lat1 * DEG) * Math.cos(lat2 * DEG) * Math.sin(dLng / 2) ** 2;
  return 2 * EARTH_KM * Math.asin(Math.min(1, Math.sqrt(a)));
}

/**
 * Points along the arc between two surface positions, lifted to `radius`, so long segments
 * do not cut through the globe. Returns a flat [x, y, z, ...] array including both ends.
 */
export function arcPoints(lat1: number, lng1: number, lat2: number, lng2: number, radius: number, maxStepKm = 150): number[] {
  const steps = Math.max(1, Math.ceil(distanceKm(lat1, lng1, lat2, lng2) / maxStepKm));
  const a = latLngToVector(lat1, lng1, 1);
  const b = latLngToVector(lat2, lng2, 1);
  const out: number[] = [];
  for (let i = 0; i <= steps; i++) {
    const t = i / steps;
    const x = a[0] + (b[0] - a[0]) * t;
    const y = a[1] + (b[1] - a[1]) * t;
    const z = a[2] + (b[2] - a[2]) * t;
    const len = Math.hypot(x, y, z) || 1;
    out.push((x / len) * radius, (y / len) * radius, (z / len) * radius);
  }
  return out;
}
