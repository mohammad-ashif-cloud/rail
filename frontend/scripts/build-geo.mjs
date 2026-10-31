// Builds compact globe outlines from Natural Earth (public domain) GeoJSON.
//
// Usage:
//   node scripts/build-geo.mjs <ne_110m_land.geojson> <ne_10m_admin_0_countries_ind.geojson>
//
// Output (committed): public/geo/land.json, public/geo/india.json
//   { rings: number[][] }  each ring is a flat [lng, lat, lng, lat, ...] array (rounded).
// The India outline uses Natural Earth's India point-of-view edition so the boundary follows
// India's official depiction.
import { readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [landPath, indiaPath] = process.argv.slice(2);
if (!landPath || !indiaPath) {
  console.error('Usage: node scripts/build-geo.mjs <land.geojson> <countries_ind.geojson>');
  process.exit(1);
}

const outDir = join(dirname(fileURLToPath(import.meta.url)), '..', 'public', 'geo');
mkdirSync(outDir, { recursive: true });

/** Douglas–Peucker simplification on [lng, lat] points. */
function simplify(points, tolerance) {
  if (points.length < 3) return points;
  const sqTol = tolerance * tolerance;
  const keep = new Uint8Array(points.length);
  keep[0] = keep[points.length - 1] = 1;
  const stack = [[0, points.length - 1]];
  while (stack.length) {
    const [first, last] = stack.pop();
    let maxSq = 0;
    let index = -1;
    const [ax, ay] = points[first];
    const [bx, by] = points[last];
    const dx = bx - ax;
    const dy = by - ay;
    const lenSq = dx * dx + dy * dy;
    for (let i = first + 1; i < last; i++) {
      const [px, py] = points[i];
      let t = lenSq ? ((px - ax) * dx + (py - ay) * dy) / lenSq : 0;
      t = Math.max(0, Math.min(1, t));
      const ex = ax + t * dx - px;
      const ey = ay + t * dy - py;
      const sq = ex * ex + ey * ey;
      if (sq > maxSq) {
        maxSq = sq;
        index = i;
      }
    }
    if (maxSq > sqTol && index > 0) {
      keep[index] = 1;
      stack.push([first, index], [index, last]);
    }
  }
  return points.filter((_, i) => keep[i]);
}

function ringsOf(geometry) {
  if (!geometry) return [];
  if (geometry.type === 'Polygon') return geometry.coordinates;
  if (geometry.type === 'MultiPolygon') return geometry.coordinates.flat();
  return [];
}

function encode(rings, tolerance, minPoints = 4) {
  return rings
    .map((ring) => simplify(ring, tolerance))
    .filter((ring) => ring.length >= minPoints)
    .map((ring) => ring.flatMap(([lng, lat]) => [Math.round(lng * 1000) / 1000, Math.round(lat * 1000) / 1000]));
}

const land = JSON.parse(readFileSync(landPath, 'utf8'));
const landRings = encode(land.features.flatMap((f) => ringsOf(f.geometry)), 0.08);
writeFileSync(join(outDir, 'land.json'), JSON.stringify({ source: 'Natural Earth 1:110m land (public domain)', rings: landRings }));

const countries = JSON.parse(readFileSync(indiaPath, 'utf8'));
const india = countries.features.find((f) => (f.properties.ADM0_A3 ?? f.properties.adm0_a3) === 'IND');
if (!india) throw new Error('India feature not found');
const indiaRings = encode(ringsOf(india.geometry), 0.015, 8);
writeFileSync(
  join(outDir, 'india.json'),
  JSON.stringify({ source: 'Natural Earth 1:10m admin-0, India point of view (public domain)', rings: indiaRings }),
);

const count = (rings) => rings.reduce((n, r) => n + r.length / 2, 0);
console.log(`land: ${landRings.length} rings, ${count(landRings)} points`);
console.log(`india: ${indiaRings.length} rings, ${count(indiaRings)} points`);
