/**
 * Basemap configuration. Defaults to the public OpenFreeMap instance (OpenMapTiles schema; commercial use allowed,
 * no key, attribution required, no SLA). For production, self-host the same tiles and point these variables at them;
 * see docs/map.md.
 */
export const MAP_TILES_URL = process.env.NEXT_PUBLIC_MAP_TILES_URL ?? 'https://tiles.openfreemap.org/planet';
export const MAP_GLYPHS_URL = process.env.NEXT_PUBLIC_MAP_GLYPHS_URL ?? 'https://tiles.openfreemap.org/fonts/{fontstack}/{range}.pbf';
export const MAP_FONT = ['Noto Sans Regular'];

export const MAP_ATTRIBUTION =
  '<a href="https://openfreemap.org" target="_blank" rel="noopener">OpenFreeMap</a> ' +
  '<a href="https://www.openmaptiles.org/" target="_blank" rel="noopener">&copy; OpenMapTiles</a> ' +
  'Data from <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>';

/** Served from our origin by scripts/copy-maplibre-worker.mjs. The version query busts caches on upgrades. */
export const MAP_WORKER_URL = '/vendor/maplibre/maplibre-gl-worker.mjs?v=6.14.0';

/** Origins the browser must be allowed to fetch for the basemap (used by the Content-Security-Policy). */
export function mapOrigins(): string[] {
  const origins = new Set<string>();
  for (const url of [MAP_TILES_URL, MAP_GLYPHS_URL]) {
    try {
      origins.add(new URL(url.replace(/\{[^}]+\}/g, 'x')).origin);
    } catch {
      // Relative URL (self-hosted on our origin): covered by 'self'.
    }
  }
  return [...origins];
}
