'use client';

import 'maplibre-gl/dist/maplibre-gl.css';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { GeoJSONSource, Map as MapLibreMap, MapLayerMouseEvent } from 'maplibre-gl';
import type { ExpressionSpecification } from '@maplibre/maplibre-gl-style-spec';
import type { LocationType, RadarNetwork, RadarTrain, TrainCategory, TrainRouteResponse } from '@/lib/api/types';
import { INDIA_CENTER, homeView } from '@/lib/geo';
import { MAP_FONT, MAP_WORKER_URL, mapOrigins } from '@/lib/map/config';
import { CATEGORY_STYLES, TRAIN_CATEGORIES } from '@/lib/trains/categories';
import { loadTrainIcon, parseTrainIconId } from '@/lib/trains/trainIcon';
import { useRadarStore } from '@/store/radarStore';
import type { OutlineData } from '../globe/Outlines';
import { TrainTooltip } from '../TrainTooltip';
import { CellDetails, CellStack } from '@/components/cells/CellDetails';
import { CellAttribution, CellLayerStatusLine } from '@/components/cells/CellNotes';
import { CELL_HIT_LAYERS } from '@/components/cells/cellLayers';
import { useCellLayer } from '@/components/cells/useCellLayer';
import { BASE_SOURCE, CORRIDOR_LAYERS, MAP_COLORS, railverseStyle } from './railverseStyle';
import {
  CLUSTER_MAX_ZOOM,
  boundsOf,
  connectionsGeoJSON,
  outlineGeoJSON,
  routeGeoJSON,
  stationsGeoJSON,
  trainIconSize,
  trainsGeoJSON,
} from './overlays';

export interface MapViewProps {
  india: OutlineData | null;
  network: RadarNetwork | null;
  trains: RadarTrain[];
  route: TrainRouteResponse | null;
  /** The map could not start (no WebGL, or MapLibre failed): show the 2D fallback. */
  onFatal: () => void;
  /** Basemap tiles failed to load; railway overlays still work on the plain background. */
  onBasemapError: (failed: boolean) => void;
}

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };

const STATION_LAYERS = ['rv-stations', 'rv-junctions', 'rv-station-labels', 'rv-station-selected'];
const TRAIN_LAYERS = [
  'rv-train-clusters',
  'rv-train-cluster-count',
  'rv-trains',
  'rv-train-labels',
  'rv-train-pulse',
  'rv-train-selected',
  'rv-train-selected-label',
];
const TRAIN_HIT_LAYERS = new Set(['rv-trains', 'rv-train-selected']);
const INTERACTIVE = ['rv-train-selected', 'rv-trains', 'rv-train-clusters', 'rv-junctions', 'rv-stations'];

const SELECTED_SCALE = 1.4;
/** Pulse rings after a selection, then the ring stays still (no endless repaints). */
const PULSE_MS = 1600;
const PULSE_COUNT = 3;

const categoryColor = [
  'match',
  ['get', 'category'],
  ...TRAIN_CATEGORIES.flatMap((c) => [c, CATEGORY_STYLES[c].color]),
  CATEGORY_STYLES.unknown.color,
] as unknown as ExpressionSpecification;
const notCluster: ExpressionSpecification = ['!', ['has', 'point_count']];

function easeOutBack(x: number) {
  const c1 = 1.70158;
  return 1 + (c1 + 1) * (x - 1) ** 3 + c1 * (x - 1) ** 2;
}

type Tooltip = { x: number; y: number } & (
  | { kind: 'train'; number: string; name: string; category: TrainCategory; location: LocationType; demo: boolean }
  | { kind: 'text'; label: string }
);

/** Fewer stations when zoomed out, ranked by scheduled services (the same idea as the 3D globe). */
const stationDensity: ExpressionSpecification = [
  'step',
  ['zoom'],
  ['>=', ['get', 'traffic'], 40],
  4.5,
  ['>=', ['get', 'traffic'], 15],
  5.5,
  ['>=', ['get', 'traffic'], 4],
  7,
  true,
];
const junctionDensity: ExpressionSpecification = ['step', ['zoom'], ['>=', ['get', 'traffic'], 20], 5, ['>=', ['get', 'traffic'], 5], 6.5, true];

function reducedMotion() {
  return typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** Keep the focused point clear of the side panel (desktop) or bottom sheet (mobile). */
function panelPadding() {
  return window.innerWidth < 768
    ? { top: 40, left: 20, right: 20, bottom: Math.round(window.innerHeight * 0.46) + 16 }
    : { top: 60, left: 392, right: 60, bottom: 40 };
}

function addOverlays(map: MapLibreMap) {
  for (const id of ['rv-india', 'rv-connections', 'rv-route', 'rv-route-halts', 'rv-stations-src', 'rv-train-selected-src']) {
    map.addSource(id, { type: 'geojson', data: EMPTY });
  }
  // Clustering runs in the worker; the selected train has its own unclustered source so it is never hidden.
  map.addSource('rv-trains-src', {
    type: 'geojson',
    data: EMPTY,
    cluster: true,
    clusterMaxZoom: CLUSTER_MAX_ZOOM,
    clusterRadius: 42,
    clusterMinPoints: 3,
  });

  map.addLayer({
    id: 'rv-india',
    type: 'line',
    source: 'rv-india',
    layout: { 'line-join': 'round' },
    paint: {
      'line-color': MAP_COLORS.india,
      'line-width': ['interpolate', ['linear'], ['zoom'], 2, 0.8, 6, 1.6],
      // A country-scale outline: it would cut across coastlines at city zoom, where OSM boundaries take over.
      'line-opacity': ['interpolate', ['linear'], ['zoom'], 5.5, 0.85, 8, 0],
    },
  });
  map.addLayer({
    id: 'rv-connections',
    type: 'line',
    source: 'rv-connections',
    paint: {
      'line-color': '#60a5fa',
      'line-width': ['interpolate', ['linear'], ['zoom'], 3, 0.5, 8, 1.2],
      'line-dasharray': [1.5, 2],
      // Fade out as the OpenStreetMap track geometry becomes visible.
      'line-opacity': ['interpolate', ['linear'], ['zoom'], 3, 0.5, 7, 0.28, 10, 0.1],
    },
  });
  map.addLayer({
    id: 'rv-route-glow',
    type: 'line',
    source: 'rv-route',
    layout: { 'line-join': 'round', 'line-cap': 'round' },
    paint: { 'line-color': '#fbbf24', 'line-width': 10, 'line-opacity': 0.18, 'line-blur': 4 },
  });
  map.addLayer({
    id: 'rv-route',
    type: 'line',
    source: 'rv-route',
    layout: { 'line-join': 'round', 'line-cap': 'round' },
    paint: { 'line-color': '#fde68a', 'line-width': ['interpolate', ['linear'], ['zoom'], 3, 1.8, 10, 3.2] },
  });
  map.addLayer({
    id: 'rv-stations',
    type: 'circle',
    source: 'rv-stations-src',
    filter: ['all', ['!=', ['get', 'junction'], true], stationDensity],
    paint: {
      'circle-color': '#7cc8f0',
      'circle-opacity': 0.85,
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 3, 1.2, 8, 2.8, 12, 4.5],
    },
  });
  map.addLayer({
    id: 'rv-junctions',
    type: 'circle',
    source: 'rv-stations-src',
    filter: ['all', ['==', ['get', 'junction'], true], junctionDensity],
    paint: {
      'circle-color': MAP_COLORS.background,
      'circle-stroke-color': '#e0f2fe',
      'circle-stroke-width': ['interpolate', ['linear'], ['zoom'], 3, 1, 9, 1.8],
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 3, 2, 8, 4, 12, 6.5],
    },
  });
  map.addLayer({
    id: 'rv-route-halts',
    type: 'circle',
    source: 'rv-route-halts',
    paint: {
      'circle-color': MAP_COLORS.background,
      'circle-stroke-color': '#fde68a',
      'circle-stroke-width': 1.6,
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 3, 2.5, 10, 4.5],
    },
  });
  map.addLayer({
    id: 'rv-station-selected',
    type: 'circle',
    source: 'rv-stations-src',
    filter: ['==', ['get', 'code'], ''],
    paint: { 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-color': '#fbbf24', 'circle-stroke-width': 2.5, 'circle-radius': 9 },
  });
  map.addLayer({
    id: 'rv-station-labels',
    type: 'symbol',
    source: 'rv-stations-src',
    minzoom: 7,
    filter: ['step', ['zoom'], ['all', ['==', ['get', 'junction'], true], ['>=', ['get', 'traffic'], 30]], 9, ['any', ['==', ['get', 'junction'], true], ['>=', ['get', 'traffic'], 10]], 11, true],
    layout: {
      'text-field': ['get', 'name'],
      'text-font': ['Noto Sans Regular'],
      'text-size': 11,
      'text-offset': [0, 1.1],
      'text-anchor': 'top',
      'text-optional': true,
      'symbol-sort-key': ['-', 0, ['get', 'traffic']],
    },
    paint: { 'text-color': '#bfe6fb', 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.2 },
  });
  map.addLayer({
    id: 'rv-train-clusters',
    type: 'circle',
    source: 'rv-trains-src',
    filter: ['has', 'point_count'],
    paint: {
      'circle-color': 'rgba(8, 16, 31, 0.88)',
      'circle-stroke-color': '#4cc9f0',
      'circle-stroke-width': 1.6,
      'circle-stroke-opacity': 0.85,
      'circle-radius': ['step', ['get', 'point_count'], 13, 10, 16, 30, 19, 80, 23],
    },
  });
  map.addLayer({
    id: 'rv-train-cluster-count',
    type: 'symbol',
    source: 'rv-trains-src',
    filter: ['has', 'point_count'],
    layout: {
      'text-field': ['get', 'point_count_abbreviated'],
      'text-font': MAP_FONT,
      'text-size': 11,
      'text-allow-overlap': true,
      'text-ignore-placement': true,
    },
    paint: { 'text-color': '#e0f2fe' },
  });
  // Icons only, no glyphs: trains still render when the basemap font server is down.
  map.addLayer({
    id: 'rv-trains',
    type: 'symbol',
    source: 'rv-trains-src',
    filter: notCluster,
    layout: {
      'icon-image': ['get', 'icon'],
      'icon-size': trainIconSize(1),
      'icon-allow-overlap': true,
      'icon-padding': 0,
      // Ascending draw order: reported positions end up on top.
      'symbol-sort-key': ['get', 'rank'],
    },
    paint: { 'icon-opacity': ['case', ['==', ['get', 'is_demo'], true], 0.85, 1] },
  });
  map.addLayer({
    id: 'rv-train-labels',
    type: 'symbol',
    source: 'rv-trains-src',
    filter: notCluster,
    minzoom: 6.5,
    layout: {
      'text-field': ['get', 'number'],
      'text-font': MAP_FONT,
      'text-size': 10.5,
      // Labels try each side of their marker and drop out where they would collide.
      'text-variable-anchor': ['bottom', 'right', 'left', 'top'],
      'text-radial-offset': ['interpolate', ['linear'], ['zoom'], 6.5, 1.1, 12, 1.6],
      'text-padding': 3,
      'symbol-sort-key': ['-', 0, ['get', 'rank']],
    },
    paint: { 'text-color': '#f8fafc', 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.4 },
  });
  map.addLayer({
    id: 'rv-train-pulse',
    type: 'circle',
    source: 'rv-train-selected-src',
    paint: {
      'circle-color': categoryColor,
      'circle-opacity': 0.12,
      'circle-radius': 18,
      'circle-stroke-color': categoryColor,
      'circle-stroke-width': 2,
      'circle-stroke-opacity': 0.6,
    },
  });
  map.addLayer({
    id: 'rv-train-selected',
    type: 'symbol',
    source: 'rv-train-selected-src',
    layout: {
      'icon-image': ['get', 'icon'],
      'icon-size': trainIconSize(SELECTED_SCALE),
      'icon-allow-overlap': true,
      'icon-ignore-placement': true,
    },
  });
  map.addLayer({
    id: 'rv-train-selected-label',
    type: 'symbol',
    source: 'rv-train-selected-src',
    layout: {
      'text-field': ['get', 'number'],
      'text-font': MAP_FONT,
      'text-size': 12.5,
      'text-anchor': 'bottom',
      'text-offset': [0, -2.1],
      'text-allow-overlap': true,
      'text-ignore-placement': true,
    },
    paint: { 'text-color': '#ffffff', 'text-halo-color': MAP_COLORS.background, 'text-halo-width': 2 },
  });
}

function setData(map: MapLibreMap, source: string, data: GeoJSON.GeoJSON) {
  (map.getSource(source) as GeoJSONSource | undefined)?.setData(data);
}

function setVisible(map: MapLibreMap, ids: readonly string[], visible: boolean) {
  for (const id of ids) {
    if (map.getLayer(id)) map.setLayoutProperty(id, 'visibility', visible ? 'visible' : 'none');
  }
}

export default function MapView({ india, network, trains, route, onFatal, onBasemapError }: MapViewProps) {
  const container = useRef<HTMLDivElement>(null);
  const mapRef = useRef<MapLibreMap | null>(null);
  const [ready, setReady] = useState(false);
  // The loaded map as state (not just the ref) so the cell layer hook re-runs when it appears.
  const [loadedMap, setLoadedMap] = useState<MapLibreMap | null>(null);
  const [tooltip, setTooltip] = useState<Tooltip | null>(null);

  const layers = useRadarStore((s) => s.layers);
  const cellFilters = useRadarStore((s) => s.cellFilters);
  // Estimated cell locations, drawn under the railway overlays; trains and stations keep click priority.
  const cellLayer = useCellLayer(loadedMap, { enabled: layers.cells, filters: cellFilters, blockingLayers: INTERACTIVE, beforeId: 'rv-route-glow' });
  const focus = useRadarStore((s) => s.focus);
  const selectedTrain = useRadarStore((s) => s.selectedTrain);
  const selectedStation = useRadarStore((s) => s.selectedStation);

  // Callbacks change identity on every parent render; the map is created once.
  const callbacks = useRef({ onFatal, onBasemapError });
  useEffect(() => {
    callbacks.current = { onFatal, onBasemapError };
  });

  useEffect(() => {
    let cancelled = false;
    let map: MapLibreMap | null = null;
    const onResize = () => map?.setPadding(panelPadding());

    void import('maplibre-gl')
      .then((maplibre) => {
        if (cancelled || !container.current) return;
        maplibre.setWorkerUrl(MAP_WORKER_URL);
        const home = homeView(window.innerWidth);
        try {
          map = new maplibre.Map({
            container: container.current,
            style: railverseStyle(),
            center: [INDIA_CENTER.lng, INDIA_CENTER.lat],
            zoom: home.zoom,
            minZoom: 1.5,
            maxZoom: 15,
            // Added below as a control in the bottom-left so the legend never covers it.
            attributionControl: false,
            renderWorldCopies: false,
            dragRotate: false,
            pitchWithRotate: false,
            fadeDuration: 150,
          });
        } catch {
          callbacks.current.onFatal();
          return;
        }
        mapRef.current = map;
        // Browser QA scripts drive the camera through this; absent from production builds.
        if (process.env.NODE_ENV === 'development') (window as unknown as { __rvMap?: MapLibreMap }).__rvMap = map;
        // Train sprites are rasterised from the SVG pictogram the first time a combination is needed.
        const pixelRatio = Math.min(3, Math.max(2, Math.ceil(window.devicePixelRatio || 1)));
        map.setMissingStyleImageResolver(async (id) => {
          const spec = parseTrainIconId(id);
          if (!spec || !map || map.hasImage(id)) return;
          const image = await loadTrainIcon({ ...spec, pixelRatio });
          if (!cancelled && map && !map.hasImage(id)) map.addImage(id, image, { pixelRatio });
        });
        map.touchZoomRotate.disableRotation();
        map.setPadding(panelPadding());
        map.addControl(new maplibre.NavigationControl({ showCompass: false }), 'top-right');
        map.addControl(new maplibre.ScaleControl({ unit: 'metric', maxWidth: 110 }), 'bottom-left');
        map.addControl(new maplibre.AttributionControl({ compact: true }), 'bottom-left');
        // Compact attribution starts expanded; keep it to the (i) button so it does not cover the map on phones.
        map.once('idle', () => map?.getContainer().querySelector('.maplibregl-ctrl-attrib')?.classList.remove('maplibregl-compact-show'));

        let tileErrors = 0;
        const basemapOrigins = mapOrigins();
        map.on('error', (e) => {
          const sourceId = (e as { sourceId?: string }).sourceId;
          // A failed request carries its URL (AJAXError), not always a source id.
          const url = String((e.error as { url?: string } | undefined)?.url ?? '');
          if (sourceId === BASE_SOURCE || basemapOrigins.some((o) => url.startsWith(o)) || url.includes('/fonts/')) {
            // One failure is enough: when the tile index itself fails, no further requests (or errors) follow.
            tileErrors++;
            callbacks.current.onBasemapError(true);
          } else {
            // Style or layer errors are bugs; MapLibre only logs them itself when nobody listens.
            console.error(e.error);
          }
        });
        map.on('data', (e) => {
          // Recovered once a basemap tile actually arrives (a failed source also reports itself as loaded).
          const ev = e as { sourceId?: string; tile?: unknown };
          if (tileErrors > 0 && e.dataType === 'source' && ev.sourceId === BASE_SOURCE && ev.tile) {
            tileErrors = 0;
            callbacks.current.onBasemapError(false);
          }
        });
        // 'style.load', not 'load': 'load' waits for every source, so a basemap outage would also hide the railway layers.
        map.once('style.load', () => {
          if (!map) return;
          addOverlays(map);
          setReady(true);
          setLoadedMap(map);
        });

        const store = useRadarStore.getState;
        const hitAt = (point: MapLayerMouseEvent['point']) =>
          map!.queryRenderedFeatures(point, { layers: INTERACTIVE.filter((id) => map!.getLayoutProperty(id, 'visibility') !== 'none') })[0];
        map.on('mousemove', (e: MapLayerMouseEvent) => {
          if (!map?.getLayer('rv-trains')) return;
          const hit = hitAt(e.point);
          const cellHit = !hit && map.getLayer('rv-cells') && map.getLayoutProperty('rv-cells', 'visibility') !== 'none'
            ? map.queryRenderedFeatures(e.point, { layers: [...CELL_HIT_LAYERS] }).length > 0
            : false;
          map.getCanvas().style.cursor = hit || cellHit ? 'pointer' : '';
          if (!hit) return setTooltip(null);
          const p = hit.properties as Record<string, string | number | boolean>;
          const at = { x: e.point.x, y: e.point.y };
          if (TRAIN_HIT_LAYERS.has(hit.layer.id)) {
            setTooltip({
              ...at,
              kind: 'train',
              number: String(p.number),
              name: String(p.name),
              category: p.category as TrainCategory,
              location: p.location_type as LocationType,
              demo: p.is_demo === true,
            });
          } else if (hit.layer.id === 'rv-train-clusters') {
            setTooltip({ ...at, kind: 'text', label: `${p.point_count} trains · click to zoom in` });
          } else {
            setTooltip({ ...at, kind: 'text', label: `${p.name} (${p.code})` });
          }
        });
        map.on('mouseout', () => setTooltip(null));
        map.on('click', (e) => {
          if (!map?.getLayer('rv-trains')) return;
          const hit = hitAt(e.point);
          if (!hit) return store().selectStation(null);
          const [lng, lat] = (hit.geometry as GeoJSON.Point).coordinates;
          const p = hit.properties as Record<string, string | number>;
          if (hit.layer.id === 'rv-train-clusters') {
            const source = map.getSource('rv-trains-src') as GeoJSONSource;
            void source
              .getClusterExpansionZoom(Number(p.cluster_id))
              .then((z) => map?.easeTo({ center: [lng, lat], zoom: Math.min(z + 0.3, 15), duration: reducedMotion() ? 0 : 700 }))
              .catch(() => undefined);
            return;
          }
          const zoom = Math.max(map.getZoom(), 7.5);
          if (TRAIN_HIT_LAYERS.has(hit.layer.id)) store().selectTrain(String(p.number));
          else store().selectStation(String(p.code));
          store().focusOn(lat, lng, 1.8, zoom);
        });

        window.addEventListener('resize', onResize);
      })
      .catch(() => callbacks.current.onFatal());

    return () => {
      cancelled = true;
      window.removeEventListener('resize', onResize);
      map?.remove();
      mapRef.current = null;
      setReady(false);
      setLoadedMap(null);
    };
  }, []);

  // Data → sources.
  const stationData = useMemo(() => (network ? stationsGeoJSON(network) : null), [network]);
  const connectionData = useMemo(() => (network ? connectionsGeoJSON(network) : null), [network]);
  const routeData = useMemo(() => (route ? routeGeoJSON(route.stops) : null), [route]);

  useEffect(() => {
    if (ready && india) setData(mapRef.current!, 'rv-india', outlineGeoJSON(india));
  }, [ready, india]);
  useEffect(() => {
    if (!ready || !stationData || !connectionData) return;
    setData(mapRef.current!, 'rv-stations-src', stationData);
    setData(mapRef.current!, 'rv-connections', connectionData);
  }, [ready, stationData, connectionData]);
  const trainData = useMemo(() => trainsGeoJSON(trains, selectedTrain), [trains, selectedTrain]);
  const hasSelectedMarker = trainData.selected.features.length > 0;
  useEffect(() => {
    if (!ready) return;
    setData(mapRef.current!, 'rv-trains-src', trainData.others);
    setData(mapRef.current!, 'rv-train-selected-src', trainData.selected);
  }, [ready, trainData]);

  // Selection animation: the marker pops up to its selected size, then a few pulse rings.
  useEffect(() => {
    if (!ready || !selectedTrain || !hasSelectedMarker) return;
    const map = mapRef.current!;
    const settle = () => {
      map.setLayoutProperty('rv-train-selected', 'icon-size', trainIconSize(SELECTED_SCALE));
      map.setPaintProperty('rv-train-pulse', 'circle-radius', 18);
      map.setPaintProperty('rv-train-pulse', 'circle-stroke-opacity', 0.6);
    };
    if (reducedMotion()) return settle();
    let frame = 0;
    const start = performance.now();
    const tick = (now: number) => {
      const t = now - start;
      if (t < 350) map.setLayoutProperty('rv-train-selected', 'icon-size', trainIconSize(0.8 + (SELECTED_SCALE - 0.8) * easeOutBack(t / 350)));
      if (t >= PULSE_MS * PULSE_COUNT) return settle();
      const p = (t % PULSE_MS) / PULSE_MS;
      map.setPaintProperty('rv-train-pulse', 'circle-radius', 12 + 20 * p);
      map.setPaintProperty('rv-train-pulse', 'circle-stroke-opacity', 0.9 * (1 - p));
      frame = requestAnimationFrame(tick);
    };
    frame = requestAnimationFrame(tick);
    return () => {
      cancelAnimationFrame(frame);
      if (map.getLayer('rv-train-selected')) settle();
    };
  }, [ready, selectedTrain, hasSelectedMarker]);
  useEffect(() => {
    if (!ready) return;
    const map = mapRef.current!;
    setData(map, 'rv-route', routeData?.line ?? EMPTY);
    setData(map, 'rv-route-halts', routeData?.halts ?? EMPTY);
    const bounds = routeData ? boundsOf(routeData.line.geometry.coordinates as [number, number][]) : null;
    if (bounds) map.fitBounds(bounds, { padding: 60, maxZoom: 9, duration: reducedMotion() ? 0 : 1200 });
  }, [ready, routeData]);
  useEffect(() => {
    if (ready) mapRef.current!.setFilter('rv-station-selected', ['==', ['get', 'code'], selectedStation ?? '']);
  }, [ready, selectedStation]);

  // Layer toggles.
  useEffect(() => {
    if (!ready) return;
    const map = mapRef.current!;
    setVisible(map, CORRIDOR_LAYERS, layers.corridors);
    setVisible(map, ['rv-connections'], layers.network);
    setVisible(map, STATION_LAYERS, layers.stations);
    setVisible(map, TRAIN_LAYERS, layers.trains);
  }, [ready, layers]);

  // Camera requests from the panel, the toolbar and map clicks.
  useEffect(() => {
    const map = mapRef.current;
    if (!map || !focus) return;
    map.flyTo({ center: [focus.lng, focus.lat], zoom: focus.zoom, duration: reducedMotion() ? 0 : 1400, essential: false });
  }, [focus]);

  return (
    <div className="position-absolute top-0 start-0 end-0 bottom-0">
      {/* Inline position: maplibre-gl.css sets .maplibregl-map { position: relative } and loads after our CSS. */}
      <div ref={container} className="rv-map" style={{ position: 'absolute', inset: 0 }} aria-label="Map of India's railway network" role="region" />
      {tooltip && (
        <div className="rv-radar-tooltip position-absolute" style={{ left: tooltip.x, top: tooltip.y, zIndex: 3 }}>
          {tooltip.kind === 'train' ? <TrainTooltip {...tooltip} /> : tooltip.label}
        </div>
      )}
      {layers.cells && cellLayer.status !== 'ready' && (
        <div className="rv-radar-cell-status rv-glass">
          <CellLayerStatusLine {...cellLayer} onRetry={cellLayer.reload} />
        </div>
      )}
      {cellLayer.stack && (
        <div className="rv-radar-cell-card rv-glass">
          <CellStack cells={cellLayer.stack} onPick={cellLayer.select} onClose={cellLayer.clearStack} />
          <CellAttribution className="mt-2" />
        </div>
      )}
      {cellLayer.selected && (
        <div className="rv-radar-cell-card rv-glass">
          <CellDetails cell={cellLayer.selected} onClose={() => cellLayer.select(null)} />
          <CellAttribution className="mt-2" />
        </div>
      )}
    </div>
  );
}
