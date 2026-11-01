'use client';

import 'maplibre-gl/dist/maplibre-gl.css';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { GeoJSONSource, Map as MapLibreMap, MapLayerMouseEvent } from 'maplibre-gl';
import type { ExpressionSpecification } from '@maplibre/maplibre-gl-style-spec';
import type { RadarNetwork, RadarTrain, TrainRouteResponse } from '@/lib/api/types';
import { INDIA_CENTER, homeView } from '@/lib/geo';
import { MAP_WORKER_URL, mapOrigins } from '@/lib/map/config';
import { useRadarStore } from '@/store/radarStore';
import type { OutlineData } from '../globe/Outlines';
import { LOCATION_COLORS } from '../globe/TrainMarkers';
import { BASE_SOURCE, CORRIDOR_LAYERS, MAP_COLORS, railverseStyle } from './railverseStyle';
import { boundsOf, connectionsGeoJSON, outlineGeoJSON, routeGeoJSON, stationsGeoJSON, trainsGeoJSON } from './overlays';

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
const TRAIN_LAYERS = ['rv-trains-halo', 'rv-trains', 'rv-train-labels'];
const INTERACTIVE = ['rv-trains', 'rv-junctions', 'rv-stations'];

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
const isSelected: ExpressionSpecification = ['==', ['get', 'selected'], true];
const locationColor: ExpressionSpecification = [
  'match',
  ['get', 'location_type'],
  'reported',
  LOCATION_COLORS.reported,
  'estimated',
  LOCATION_COLORS.estimated,
  'scheduled',
  LOCATION_COLORS.scheduled,
  LOCATION_COLORS.unknown,
];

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
  for (const id of ['rv-india', 'rv-connections', 'rv-route', 'rv-route-halts', 'rv-stations-src', 'rv-trains-src']) {
    map.addSource(id, { type: 'geojson', data: EMPTY });
  }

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
    id: 'rv-trains-halo',
    type: 'circle',
    source: 'rv-trains-src',
    filter: isSelected,
    paint: { 'circle-color': locationColor, 'circle-radius': 18, 'circle-opacity': 0.25, 'circle-blur': 0.6 },
  });
  map.addLayer({
    id: 'rv-trains',
    type: 'circle',
    source: 'rv-trains-src',
    paint: {
      'circle-color': locationColor,
      // Zoom may only feed a top-level interpolate, so the selected bump lives in each stop.
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 3, ['case', isSelected, 6, 3.5], 8, ['case', isSelected, 8, 5.5], 12, ['case', isSelected, 10, 7.5]],
      'circle-stroke-color': ['case', isSelected, '#ffffff', MAP_COLORS.background],
      'circle-stroke-width': ['case', isSelected, 2.2, 1.4],
      'circle-opacity': ['case', ['==', ['get', 'is_demo'], true], 0.8, 1],
    },
  });
  map.addLayer({
    id: 'rv-train-labels',
    type: 'symbol',
    source: 'rv-trains-src',
    minzoom: 7,
    layout: {
      'text-field': ['get', 'number'],
      'text-font': ['Noto Sans Regular'],
      'text-size': 11,
      'text-offset': [0, -1.3],
      'text-anchor': 'bottom',
      'text-optional': true,
    },
    paint: { 'text-color': '#f8fafc', 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.4 },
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
  const [tooltip, setTooltip] = useState<{ x: number; y: number; label: string } | null>(null);

  const layers = useRadarStore((s) => s.layers);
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
        });

        const store = useRadarStore.getState;
        map.on('mousemove', (e: MapLayerMouseEvent) => {
          if (!map?.getLayer('rv-trains')) return;
          const hit = map.queryRenderedFeatures(e.point, { layers: INTERACTIVE.filter((id) => map!.getLayoutProperty(id, 'visibility') !== 'none') })[0];
          map.getCanvas().style.cursor = hit ? 'pointer' : '';
          if (!hit) return setTooltip(null);
          const p = hit.properties as Record<string, string>;
          setTooltip({ x: e.point.x, y: e.point.y, label: hit.layer.id === 'rv-trains' ? p.label : `${p.name} (${p.code})` });
        });
        map.on('mouseout', () => setTooltip(null));
        map.on('click', (e) => {
          if (!map?.getLayer('rv-trains')) return;
          const hit = map.queryRenderedFeatures(e.point, { layers: INTERACTIVE.filter((id) => map!.getLayoutProperty(id, 'visibility') !== 'none') })[0];
          if (!hit) return store().selectStation(null);
          const [lng, lat] = (hit.geometry as GeoJSON.Point).coordinates;
          const p = hit.properties as Record<string, string>;
          const zoom = Math.max(map.getZoom(), 7.5);
          if (hit.layer.id === 'rv-trains') store().selectTrain(p.number);
          else store().selectStation(p.code);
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
  useEffect(() => {
    if (ready) setData(mapRef.current!, 'rv-trains-src', trainsGeoJSON(trains, selectedTrain));
  }, [ready, trains, selectedTrain]);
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
          {tooltip.label}
        </div>
      )}
    </div>
  );
}
