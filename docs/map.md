# Map (Live Radar)

Last updated: 2026-11-01

## Architecture

```text
Laravel API (/radar/network, /radar/trains, /trains/{n}/route)   ← one railway data system
          │
          ▼
useRadarData / useTrainRoute + radarStore (Zustand)               ← shared by both views
          │
   ┌──────┴──────────────────────────────┐
   ▼                                     ▼
MapView (default)                        GlobeScene ("3D globe" in the layers menu)
MapLibre GL JS 6.14, globe projection    Three.js / React Three Fiber (original radar)
at low zoom → flat map when zoomed in
basemap: OpenMapTiles vector tiles
overlays: GeoJSON built in map/overlays.ts
   │
   └─ no WebGL / engine failure → FallbackMap (SVG)
```

- `src/components/radar/map/railverseStyle.ts`: the dark basemap style (water, land use, roads, OSM railway track,
  boundaries, city/state labels).
- `src/components/radar/map/overlays.ts`: pure functions turning API data into GeoJSON (stations, junctions,
  timetable connections, India outline, selected route, trains). Unit-tested.
- `src/components/radar/map/MapView.tsx`: map lifecycle, layers, interaction, camera.
- `src/lib/map/config.ts`: tile/glyph URLs (env-configurable), attribution, worker URL; `next.config.ts` adds the
  tile origins to the CSP `connect-src`.
- MapLibre's worker is copied to `public/vendor/maplibre/` by `scripts/copy-maplibre-worker.mjs` (`predev`/`prebuild`).

## Layers and what they mean

| Layer | Source | Notes |
|---|---|---|
| Railway track (cyan) | OpenStreetMap via OpenMapTiles `transportation class=rail` | Real track geometry. The tiles only carry rail from **zoom 8**. |
| Timetable connections (dashed blue) | datameet 2016 timetable, consecutive points | Straight lines, **not** track. Fade out as track appears. |
| Stations / junctions | datameet 2016 coordinates | Junction = Indian Railways name suffix "Jn"/"Junction" (ring marker). Fewer stations when zoomed out, ranked by scheduled services. |
| Selected route (amber) | `/trains/{n}/route` stops | Straight between consecutive timetable points (pass-through points included). |
| Trains | `/radar/trains` | Colour = `location_type`; DEMO trains are labelled. Estimated positions are never shown as GPS. |
| India boundary | Natural Earth, India point-of-view edition (`public/geo/india.json`) | Shown up to zoom ~8; OSM disputed/claimed country lines are hidden. |

## Tile provider

**OpenFreeMap** public instance (`https://tiles.openfreemap.org/planet`), checked 2026-11-01:
commercial use allowed, no API key, no view limits, attribution required
("OpenFreeMap © OpenMapTiles Data from OpenStreetMap", shown by the map), **no SLA**. Data: OpenStreetMap (ODbL).

Not used: `tile.openstreetmap.org` (usage policy forbids app traffic), Carto/Stadia/MapTiler free tiers
(non-commercial only), CesiumJS (heavy; realistic imagery/terrain generally needs Cesium ion or other paid terms).

**Before production:** self-host the same OpenMapTiles-schema tiles (OpenFreeMap's stack is MIT and publishes weekly
planet builds; an India-only extract keeps it small) and set:

```env
NEXT_PUBLIC_MAP_TILES_URL=https://<your-domain>/tiles/planet      # TileJSON URL
NEXT_PUBLIC_MAP_GLYPHS_URL=https://<your-domain>/fonts/{fontstack}/{range}.pbf
```

These are build-time variables: rebuild the frontend after changing them. The CSP follows automatically.

## Compliance item before launch

OpenStreetMap boundaries follow the situation on the ground. The style hides disputed/claimed country lines and draws
India's boundary from the Natural Earth India point-of-view outline, but **state boundaries and the high-zoom view come
from OSM**. Have the rendering checked against Survey of India's official depiction before a public launch in India.

## Failure behaviour

- Basemap tiles unreachable: railway overlays still render on the plain background and the panel shows a warning.
- No WebGL, or MapLibre fails to start: the SVG fallback map is shown.
- `prefers-reduced-motion`: camera moves jump instead of animating.

## Testing

Unit: `src/components/radar/map/overlays.test.ts`. Browser QA (real headed Chrome, 2026-11-01): India view; Delhi,
Mumbai, Kolkata, Chennai, Bengaluru; zoom/pan with real input; station click; train selection with route; layer toggles
and view switch; fly-to frame times (median 16.7 ms); mobile layout; blocked tiles; WebGL disabled.
