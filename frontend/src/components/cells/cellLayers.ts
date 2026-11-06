import type { ExpressionSpecification } from '@maplibre/maplibre-gl-style-spec';
import type { Map as MapLibreMap } from 'maplibre-gl';
import { MAP_FONT } from '@/lib/map/config';
import { RADIO_STYLES, RADIO_TYPES } from '@/lib/cells/cells';

/** Map sources/layers for stored cell locations, shared by Live Radar and the Cell towers page. */
export const CELL_SOURCE = 'rv-cells-src';
export const CELL_RANGE_SOURCE = 'rv-cell-range';
export const CELL_LAYERS = ['rv-cell-range-fill', 'rv-cell-range-line', 'rv-cell-clusters', 'rv-cell-cluster-count', 'rv-cells', 'rv-cell-selected'] as const;
export const CELL_HIT_LAYERS = ['rv-cells', 'rv-cell-clusters'] as const;
/** Individual cells from this zoom; clusters below it. */
export const CELL_CLUSTER_MAX_ZOOM = 13;

/** Shown by MapLibre's attribution control whenever the cell layer is drawn (CC BY-SA 4.0). */
export const CELL_MAP_ATTRIBUTION =
  'Cell tower data from <a href="https://opencellid.org" target="_blank" rel="noopener">OpenCellID</a>, ' +
  '<a href="https://creativecommons.org/licenses/by-sa/4.0/" target="_blank" rel="noopener">CC BY-SA 4.0</a> (filtered and quality-labelled)';

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };

const radioColor = ['match', ['get', 'radio'], ...RADIO_TYPES.flatMap((r) => [r, RADIO_STYLES[r].color]), '#94a3b8'] as unknown as ExpressionSpecification;

/** Less certain positions are drawn fainter, never hidden. */
const qualityOpacity: ExpressionSpecification = ['match', ['get', 'quality'], 'high', 0.95, 'medium', 0.8, 0.5];

/** Adds the cell sources and layers once. `beforeId` keeps them under existing overlays (trains, routes). */
export function addCellLayers(map: MapLibreMap, beforeId?: string) {
  if (map.getSource(CELL_SOURCE)) return;
  const before = beforeId && map.getLayer(beforeId) ? beforeId : undefined;
  map.addSource(CELL_SOURCE, {
    type: 'geojson',
    data: EMPTY,
    cluster: true,
    clusterMaxZoom: CELL_CLUSTER_MAX_ZOOM,
    clusterRadius: 40,
    attribution: CELL_MAP_ATTRIBUTION,
  });
  map.addSource(CELL_RANGE_SOURCE, { type: 'geojson', data: EMPTY });

  map.addLayer(
    { id: 'rv-cell-range-fill', type: 'fill', source: CELL_RANGE_SOURCE, paint: { 'fill-color': '#e2e8f0', 'fill-opacity': 0.07 } },
    before,
  );
  map.addLayer(
    {
      id: 'rv-cell-range-line',
      type: 'line',
      source: CELL_RANGE_SOURCE,
      // Dashed: an estimate, not a coverage boundary.
      paint: { 'line-color': '#e2e8f0', 'line-width': 1.2, 'line-opacity': 0.6, 'line-dasharray': [2, 2] },
    },
    before,
  );
  map.addLayer(
    {
      id: 'rv-cell-clusters',
      type: 'circle',
      source: CELL_SOURCE,
      filter: ['has', 'point_count'],
      paint: {
        'circle-color': 'rgba(30, 41, 59, 0.85)',
        'circle-stroke-color': '#cbd5e1',
        'circle-stroke-width': 1.2,
        'circle-stroke-opacity': 0.7,
        'circle-radius': ['step', ['get', 'point_count'], 11, 20, 14, 100, 18, 500, 22],
      },
    },
    before,
  );
  map.addLayer(
    {
      id: 'rv-cell-cluster-count',
      type: 'symbol',
      source: CELL_SOURCE,
      filter: ['has', 'point_count'],
      layout: { 'text-field': ['get', 'point_count_abbreviated'], 'text-font': MAP_FONT, 'text-size': 10, 'text-allow-overlap': true },
      paint: { 'text-color': '#e2e8f0' },
    },
    before,
  );
  map.addLayer(
    {
      id: 'rv-cells',
      type: 'circle',
      source: CELL_SOURCE,
      filter: ['!', ['has', 'point_count']],
      // Rounded (coarse) positions are hollow rings in the technology colour: an approximate area, not a site.
      paint: {
        'circle-color': radioColor,
        'circle-opacity': ['case', ['==', ['get', 'coarse'], true], 0.12, qualityOpacity],
        'circle-radius': ['interpolate', ['linear'], ['zoom'], 9, 3, 14, 5.5],
        'circle-stroke-color': ['case', ['==', ['get', 'coarse'], true], radioColor, '#0f172a'],
        'circle-stroke-width': ['case', ['==', ['get', 'coarse'], true], 1.8, 1],
      },
    },
    before,
  );
  map.addLayer(
    {
      id: 'rv-cell-selected',
      type: 'circle',
      source: CELL_SOURCE,
      filter: ['==', ['get', 'id'], -1],
      paint: { 'circle-color': 'rgba(0,0,0,0)', 'circle-radius': 9, 'circle-stroke-color': '#f8fafc', 'circle-stroke-width': 2 },
    },
    before,
  );
}

export function setCellLayersVisible(map: MapLibreMap, visible: boolean) {
  for (const id of CELL_LAYERS) {
    if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none');
  }
}
