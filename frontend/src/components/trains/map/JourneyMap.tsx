'use client';

import 'maplibre-gl/dist/maplibre-gl.css';
import Link from 'next/link';
import { useEffect, useMemo, useRef, useState } from 'react';
import type { GeoJSONSource, Map as MapLibreMap, MapLayerMouseEvent } from 'maplibre-gl';
import type { ExpressionSpecification } from '@maplibre/maplibre-gl-style-spec';
import { Maximize2, X } from 'lucide-react';
import type { LiveStatus, NearbyTrain } from '@/lib/api/types';
import { formatLocalTime } from '@/lib/format';
import { positionText, relativeLabel } from '@/lib/trains/nearby';
import { LocationBadge } from '@/components/ui/Badges';
import type { TimelineRow } from '@/lib/journey/timeline';
import { MAP_FONT, MAP_WORKER_URL, mapOrigins } from '@/lib/map/config';
import { BASE_SOURCE, MAP_COLORS, railverseStyle } from '@/components/radar/map/railverseStyle';
import { FIT_MAX_ZOOM, fitPadding, nearbyGeoJSON, routeBounds, routeGeoJSON, stopsGeoJSON, trackGeoJSON, trainGeoJSON } from './journeyOverlays';
import { NEARBY_RELATIVES, NEARBY_STYLES, drawNearbyIcon, nearbyIconId } from './nearbyIcons';
import { boundsOf } from '@/components/radar/map/overlays';

export interface JourneyMapProps {
  rows: TimelineRow[];
  /** Status for the selected journey date only (null while it loads). */
  live: LiveStatus | null;
  selected: number | null;
  /** Fly to the selected stop (selection made outside the map). */
  flyToSelected: boolean;
  onSelect: (sequence: number) => void;
  /** Railway track geometry from the provider ([lng, lat]); null = draw straight lines between stations. */
  track?: [number, number][] | null;
  /** Other trains on the route, already filtered; drawn at the coordinates the API returned. */
  nearby?: NearbyTrain[];
  /** The selected train's name, for its marker's hover label. */
  trainName?: string;
}

const EMPTY: GeoJSON.FeatureCollection = { type: 'FeatureCollection', features: [] };

/** Same classification colours as the badges (globals.css). */
const C = {
  reported: '#34d399',
  estimated: '#fbbf24',
  scheduled: '#a78bfa',
  accent: '#4cc9f0',
  todo: '#94a3b8',
  text: '#e7edf7',
};

const displayColor: ExpressionSpecification = [
  'match',
  ['get', 'display'],
  'passed',
  C.reported,
  'current',
  C.estimated,
  ['due-passed', 'due-current'],
  C.scheduled,
  MAP_COLORS.background,
];

const trainColor: ExpressionSpecification = ['match', ['get', 'type'], 'reported', C.reported, 'estimated', C.estimated, C.scheduled];

function reducedMotion() {
  return typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
}

function addOverlays(map: MapLibreMap) {
  for (const id of ['jr-route', 'jr-stops', 'jr-nearby', 'jr-train']) map.addSource(id, { type: 'geojson', data: EMPTY });

  map.addLayer({
    id: 'jr-route-casing',
    type: 'line',
    source: 'jr-route',
    layout: { 'line-join': 'round', 'line-cap': 'round' },
    paint: { 'line-color': MAP_COLORS.background, 'line-width': 7, 'line-opacity': 0.75 },
  });
  const lineColor: ExpressionSpecification = ['case', ['==', ['get', 'part'], 'todo'], C.todo, ['==', ['get', 'confirmed'], true], C.reported, C.scheduled];
  // Solid: the provider's railway track geometry.
  map.addLayer({
    id: 'jr-track-line',
    type: 'line',
    source: 'jr-route',
    filter: ['==', ['get', 'kind'], 'track'],
    layout: { 'line-join': 'round', 'line-cap': 'round' },
    paint: {
      'line-color': lineColor,
      'line-width': ['interpolate', ['linear'], ['zoom'], 4, 2.6, 10, 4],
      'line-opacity': ['case', ['==', ['get', 'part'], 'todo'], 0.85, 1],
    },
  });
  // Dashed on purpose: a straight line between stations, unlike the solid OpenStreetMap track below it.
  map.addLayer({
    id: 'jr-route-line',
    type: 'line',
    source: 'jr-route',
    filter: ['==', ['get', 'kind'], 'approx'],
    layout: { 'line-join': 'round' },
    paint: {
      'line-color': lineColor,
      'line-width': ['interpolate', ['linear'], ['zoom'], 4, 2.2, 10, 3.6],
      'line-dasharray': [2, 1.4],
      'line-opacity': ['case', ['==', ['get', 'part'], 'todo'], 0.8, 1],
    },
  });
  map.addLayer({
    id: 'jr-pass',
    type: 'circle',
    source: 'jr-stops',
    minzoom: 7,
    filter: ['==', ['get', 'role'], 'pass'],
    paint: { 'circle-color': C.todo, 'circle-opacity': 0.7, 'circle-radius': ['interpolate', ['linear'], ['zoom'], 7, 1.5, 12, 3] },
  });
  map.addLayer({
    id: 'jr-halts',
    type: 'circle',
    source: 'jr-stops',
    filter: ['!=', ['get', 'role'], 'pass'],
    layout: { 'circle-sort-key': ['get', 'rank'] },
    paint: {
      'circle-color': displayColor,
      'circle-stroke-color': ['case', ['in', ['get', 'role'], ['literal', ['origin', 'destination']]], C.accent, C.text],
      'circle-stroke-width': ['case', ['in', ['get', 'role'], ['literal', ['origin', 'destination']]], 2.5, 1.4],
      'circle-radius': [
        'interpolate',
        ['linear'],
        ['zoom'],
        4,
        ['case', ['in', ['get', 'role'], ['literal', ['origin', 'destination']]], 6, 3],
        10,
        ['case', ['in', ['get', 'role'], ['literal', ['origin', 'destination']]], 8, 5.5],
      ],
    },
  });
  map.addLayer({
    id: 'jr-selected',
    type: 'circle',
    source: 'jr-stops',
    filter: ['==', ['get', 'sequence'], -1],
    paint: { 'circle-color': 'rgba(0,0,0,0)', 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 2.5, 'circle-radius': 12 },
  });
  map.addLayer({
    id: 'jr-labels',
    type: 'symbol',
    source: 'jr-stops',
    filter: [
      'step',
      ['zoom'],
      ['in', ['get', 'role'], ['literal', ['origin', 'destination']]],
      6.5,
      ['!=', ['get', 'role'], 'pass'],
      10,
      true,
    ],
    layout: {
      'text-field': ['get', 'name'],
      'text-font': MAP_FONT,
      'text-size': ['case', ['in', ['get', 'role'], ['literal', ['origin', 'destination']]], 12.5, 11],
      'text-variable-anchor': ['top', 'bottom', 'right', 'left'],
      'text-radial-offset': 1,
      'text-optional': true,
      'symbol-sort-key': ['-', 0, ['get', 'rank']],
    },
    paint: { 'text-color': C.text, 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.4 },
  });
  // Other trains: a halo circle (also the click target, and the fallback when canvas icons are unavailable),
  // a shape icon (▲ ahead, ▼ behind, ◆ opposite, ● alongside; hollow = timetable projection) and a label.
  if (typeof map.addImage === 'function') {
    for (const relative of NEARBY_RELATIVES) {
      for (const style of NEARBY_STYLES) {
        const image = drawNearbyIcon(relative, style);
        if (image && !map.hasImage(nearbyIconId(relative, style))) map.addImage(nearbyIconId(relative, style), image, { pixelRatio: 2 });
      }
    }
  }
  map.addLayer({
    id: 'jr-nearby-halo',
    type: 'circle',
    source: 'jr-nearby',
    paint: {
      'circle-color': ['get', 'color'],
      'circle-opacity': ['case', ['==', ['get', 'style'], 'solid'], 0.28, 0.1],
      'circle-radius': ['interpolate', ['linear'], ['zoom'], 4, 7, 10, 10],
      'circle-stroke-color': ['get', 'color'],
      'circle-stroke-width': 1,
      'circle-stroke-opacity': ['case', ['==', ['get', 'style'], 'solid'], 0.9, 0.45],
    },
  });
  map.addLayer({
    id: 'jr-nearby-icon',
    type: 'symbol',
    source: 'jr-nearby',
    layout: { 'icon-image': ['get', 'icon'], 'icon-allow-overlap': true, 'icon-ignore-placement': true },
    paint: { 'icon-opacity': ['case', ['==', ['get', 'style'], 'solid'], 1, 0.75] },
  });
  map.addLayer({
    id: 'jr-nearby-label',
    type: 'symbol',
    source: 'jr-nearby',
    // Numbers only when zoomed in, so many trains do not clutter the overview.
    minzoom: 7.5,
    layout: {
      'text-field': ['get', 'number'],
      'text-font': MAP_FONT,
      'text-size': 10.5,
      'text-variable-anchor': ['right', 'left', 'top', 'bottom'],
      'text-radial-offset': 1.1,
      'text-optional': true,
    },
    paint: { 'text-color': '#e2e8f0', 'text-halo-color': MAP_COLORS.halo, 'text-halo-width': 1.3 },
  });
  map.addLayer({
    id: 'jr-train-halo',
    type: 'circle',
    source: 'jr-train',
    paint: { 'circle-color': trainColor, 'circle-opacity': 0.18, 'circle-radius': 16, 'circle-stroke-color': trainColor, 'circle-stroke-width': 1.5, 'circle-stroke-opacity': 0.7 },
  });
  map.addLayer({
    id: 'jr-train',
    type: 'circle',
    source: 'jr-train',
    paint: { 'circle-color': trainColor, 'circle-radius': 6.5, 'circle-stroke-color': '#0b1220', 'circle-stroke-width': 2 },
  });
  // The selected train stays the most prominent marker, with its number.
  map.addLayer({
    id: 'jr-train-label',
    type: 'symbol',
    source: 'jr-train',
    layout: {
      'text-field': ['get', 'number'],
      'text-font': MAP_FONT,
      'text-size': 12.5,
      'text-anchor': 'bottom',
      'text-offset': [0, -1.4],
      'text-allow-overlap': true,
      'text-ignore-placement': true,
    },
    paint: { 'text-color': '#ffffff', 'text-halo-color': MAP_COLORS.background, 'text-halo-width': 2 },
  });
}

const NEARBY_HIT = ['jr-nearby-halo', 'jr-nearby-icon'];

/** One import of MapLibre per page, shared by every mount (React StrictMode mounts effects twice). */
let maplibreLoader: Promise<typeof import('maplibre-gl')> | null = null;
function loadMapLibre() {
  maplibreLoader ??= import('maplibre-gl').catch((e) => {
    maplibreLoader = null; // let a later mount retry a failed chunk load
    throw e;
  });
  return maplibreLoader;
}

function setData(map: MapLibreMap, source: string, data: GeoJSON.GeoJSON) {
  (map.getSource(source) as GeoJSONSource | undefined)?.setData(data);
}

/**
 * Geographic route map on the RailVerse basemap (OpenStreetMap data, the same style as the Live Radar map).
 * Starts only once its container has a size, and creates a single MapLibre instance per mount.
 */
export default function JourneyMap({ rows, live, selected, flyToSelected, onSelect, track = null, nearby = [], trainName }: JourneyMapProps) {
  const container = useRef<HTMLDivElement>(null);
  const mapRef = useRef<MapLibreMap | null>(null);
  const [ready, setReady] = useState(false);
  const [basemapFailed, setBasemapFailed] = useState(false);
  const [fatal, setFatal] = useState(false);
  const [hover, setHover] = useState<{ x: number; y: number; label: string } | null>(null);
  const [popup, setPopup] = useState<{ x: number; y: number; number: string } | null>(null);
  const nearbyRef = useRef(nearby);
  const trainNameRef = useRef(trainName);
  useEffect(() => {
    nearbyRef.current = nearby;
    trainNameRef.current = trainName;
  });

  const onSelectRef = useRef(onSelect);
  useEffect(() => {
    onSelectRef.current = onSelect;
  });

  useEffect(() => {
    const el = container.current;
    if (!el) return;
    let cancelled = false;
    let started = false;
    let map: MapLibreMap | null = null;

    const start = () => {
      started = true;
      void loadMapLibre()
        .then((maplibre) => {
          if (cancelled || !container.current) return;
          maplibre.setWorkerUrl(MAP_WORKER_URL);
          try {
            map = new maplibre.Map({
              container: container.current,
              // Flat (Mercator) for a regional route; the radar's globe projection suits the whole country.
              style: { ...railverseStyle(), projection: { type: 'mercator' } },
              center: [80.2, 22.6],
              zoom: 4,
              minZoom: 3,
              maxZoom: 15,
              attributionControl: false,
              renderWorldCopies: false,
              dragRotate: false,
              pitchWithRotate: false,
              // Embedded in a scrolling page: Ctrl/⌘ + scroll or two fingers to zoom, so the page still scrolls.
              cooperativeGestures: true,
            });
          } catch {
            setFatal(true);
            return;
          }
          mapRef.current = map;
          map.touchZoomRotate.disableRotation();
          map.addControl(new maplibre.NavigationControl({ showCompass: false }), 'top-right');
          map.addControl(new maplibre.ScaleControl({ unit: 'metric', maxWidth: 100 }), 'bottom-left');
          map.addControl(new maplibre.AttributionControl({ compact: true }), 'bottom-right');

          const basemapOrigins = mapOrigins();
          let tileErrors = 0;
          map.on('error', (e) => {
            const sourceId = (e as { sourceId?: string }).sourceId;
            const url = String((e.error as { url?: string } | undefined)?.url ?? '');
            if (sourceId === BASE_SOURCE || basemapOrigins.some((o) => url.startsWith(o)) || url.includes('/fonts/')) {
              tileErrors++;
              setBasemapFailed(true);
            } else {
              console.error(e.error);
            }
          });
          map.on('data', (e) => {
            const ev = e as { sourceId?: string; tile?: unknown; dataType?: string };
            if (tileErrors > 0 && ev.dataType === 'source' && ev.sourceId === BASE_SOURCE && ev.tile) {
              tileErrors = 0;
              setBasemapFailed(false);
            }
          });
          // 'style.load', not 'load': 'load' waits for basemap tiles, so an outage would also hide the route.
          map.once('style.load', () => {
            if (!map || cancelled) return;
            addOverlays(map);
            setReady(true);
          });

          // Other trains are on top, so they win the hit test; stations otherwise.
          const hit = (point: MapLayerMouseEvent['point']) =>
            map!.queryRenderedFeatures(point, { layers: ['jr-train', ...NEARBY_HIT, 'jr-halts', 'jr-pass'] })[0];
          map.on('mousemove', (e: MapLayerMouseEvent) => {
            if (!map?.getLayer('jr-halts')) return;
            const f = hit(e.point);
            map.getCanvas().style.cursor = f ? 'pointer' : '';
            if (!f) return setHover(null);
            if (NEARBY_HIT.includes(f.layer.id)) {
              const t = nearbyRef.current.find((n) => n.number === f.properties.number);
              return setHover(t ? { x: e.point.x, y: e.point.y, label: `${t.number} ${t.name} · ${relativeLabel(t)}` } : null);
            }
            if (f.layer.id === 'jr-train') {
              const name = trainNameRef.current;
              return setHover({ x: e.point.x, y: e.point.y, label: `${f.properties.number}${name ? ` ${name}` : ''} · ${f.properties.label}` });
            }
            setHover({ x: e.point.x, y: e.point.y, label: `${f.properties.name} (${f.properties.code})` });
          });
          map.on('mouseout', () => setHover(null));
          map.on('movestart', () => setPopup(null));
          map.on('click', (e: MapLayerMouseEvent) => {
            if (!map?.getLayer('jr-halts')) return;
            const f = hit(e.point);
            if (!f) return setPopup(null);
            // Another train opens its details; the selected train and route stay as they are.
            if (NEARBY_HIT.includes(f.layer.id)) return setPopup({ x: e.point.x, y: e.point.y, number: String(f.properties.number) });
            if (f.layer.id === 'jr-train') return setPopup(null); // the selected train itself: nothing to open
            setPopup(null);
            onSelectRef.current(Number(f.properties.sequence));
          });
        })
        .catch(() => setFatal(true));
    };

    // MapLibre needs real dimensions: a 0×0 container renders a blank canvas.
    const observer = new ResizeObserver((entries) => {
      const box = entries[0]?.contentRect;
      if (!box || box.width === 0 || box.height === 0) return;
      if (!started) start();
      else map?.resize();
    });
    observer.observe(el);

    return () => {
      cancelled = true;
      observer.disconnect();
      map?.remove();
      mapRef.current = null;
      setReady(false);
    };
  }, []);

  const stopData = useMemo(() => stopsGeoJSON(rows), [rows]);
  const routeData = useMemo(() => (track && track.length >= 2 ? trackGeoJSON(track, rows) : routeGeoJSON(rows)), [track, rows]);
  const trainData = useMemo(() => trainGeoJSON(live), [live]);
  const nearbyData = useMemo(() => nearbyGeoJSON(nearby), [nearby]);
  const popupTrain = popup ? nearby.find((t) => t.number === popup.number) ?? null : null;
  const bounds = useMemo(() => (track && track.length >= 2 ? boundsOf(track) : routeBounds(rows)), [track, rows]);

  const fitRoute = (animate: boolean) => {
    const map = mapRef.current;
    if (!map || !bounds) return;
    const width = map.getContainer().clientWidth;
    map.fitBounds(bounds, { padding: fitPadding(width), maxZoom: FIT_MAX_ZOOM, duration: animate && !reducedMotion() ? 900 : 0 });
  };

  useEffect(() => {
    if (!ready) return;
    const map = mapRef.current!;
    setData(map, 'jr-route', routeData);
    setData(map, 'jr-stops', stopData);
  }, [ready, routeData, stopData]);

  useEffect(() => {
    if (ready) setData(mapRef.current!, 'jr-train', trainData);
  }, [ready, trainData]);

  useEffect(() => {
    if (ready) setData(mapRef.current!, 'jr-nearby', nearbyData);
  }, [ready, nearbyData]);

  // Fit the whole route once the map is ready (and if the route itself changes).
  useEffect(() => {
    if (ready) fitRoute(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- fitRoute reads the latest bounds
  }, [ready, bounds]);

  useEffect(() => {
    if (!ready) return;
    const map = mapRef.current!;
    map.setFilter('jr-selected', ['==', ['get', 'sequence'], selected ?? -1]);
    if (selected === null || !flyToSelected) return;
    const stop = rows.find((r) => r.stop.sequence === selected)?.stop.station;
    if (stop?.latitude == null || stop.longitude == null) return;
    map.flyTo({ center: [stop.longitude, stop.latitude], zoom: Math.max(map.getZoom(), 9), duration: reducedMotion() ? 0 : 900, essential: false });
  }, [ready, selected, flyToSelected, rows]);

  if (fatal) {
    return (
      <div className="rv-jmap rv-jmap-fallback" role="status">
        The interactive map could not start in this browser (WebGL is required). The station list shows the full route.
      </div>
    );
  }

  return (
    <div className="rv-jmap">
      {/* Inline position: maplibre-gl.css sets .maplibregl-map { position: relative } and loads after our CSS. */}
      <div ref={container} style={{ position: 'absolute', inset: 0 }} role="region" aria-label="Geographic route map" />
      <button type="button" className="rv-jmap-fit btn btn-sm btn-rv-ghost" onClick={() => fitRoute(true)} disabled={!ready || !bounds}>
        <Maximize2 size={13} aria-hidden /> Fit route
      </button>
      {!ready && <div className="rv-jmap-loading small text-faint">Loading map…</div>}
      {basemapFailed && (
        <div className="rv-jmap-notice small" role="status">
          Basemap tiles are unavailable. Stations and the route are still shown.
        </div>
      )}
      {hover && !popup && (
        <div className="rv-radar-tooltip position-absolute" style={{ left: hover.x, top: hover.y, zIndex: 3 }}>
          {hover.label}
        </div>
      )}
      {popup && popupTrain && <NearbyPopup train={popupTrain} x={popup.x} y={popup.y} onClose={() => setPopup(null)} />}
    </div>
  );
}

function NearbyPopup({ train, x, y, onClose }: { train: NearbyTrain; x: number; y: number; onClose: () => void }) {
  const p = train.position;
  return (
    <div
      className="rv-nearby-popup"
      role="dialog"
      aria-label={`Train ${train.number}`}
      // Kept inside the map: opens below the marker near the top edge, and is clamped horizontally.
      data-below={y < 190 || undefined}
      style={{ left: `clamp(150px, ${x}px, calc(100% - 150px))`, top: y }}
      onKeyDown={(e) => e.key === 'Escape' && onClose()}
    >
      <button type="button" className="rv-nearby-popup-close" aria-label="Close" onClick={onClose}>
        <X size={14} aria-hidden />
      </button>
      <div className="fw-semibold pe-3">
        <span className="rv-mono text-info">{train.number}</span> {train.name}
      </div>
      <div className="small text-muted-rv">
        {train.from?.code ?? '—'} → {train.to?.code ?? '—'}
      </div>
      <div className="small mt-1">
        <strong>{relativeLabel(train)}</strong> · {positionText(train)}
      </div>
      {p && (
        <div className="d-flex flex-wrap gap-1 align-items-center mt-1">
          <LocationBadge type={p.source} />
          {p.is_demo && (
            <span className="rv-badge" data-type="demo">
              DEMO
            </span>
          )}
          <span className="small text-faint">
            {p.updated_at ? `updated ${formatLocalTime(p.updated_at, true)} IST` : 'timetable, not live'}
          </span>
        </div>
      )}
      <div className="small text-faint mt-1">
        Shares {train.shared_route.start_station?.code ?? '?'}–{train.shared_route.end_station?.code ?? '?'} ({Math.round(train.shared_route.overlap_percent)}% of
        this route)
      </div>
      <Link href={`/trains/${train.number}`} className="btn btn-sm btn-rv-ghost mt-2">
        View train details
      </Link>
    </div>
  );
}
