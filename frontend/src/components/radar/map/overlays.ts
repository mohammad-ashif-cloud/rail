import type { Feature, FeatureCollection, LineString, MultiLineString, Point } from 'geojson';
import type { ExpressionSpecification } from '@maplibre/maplibre-gl-style-spec';
import type { RadarNetwork, RadarTrain, TrainCategory, TrainStop } from '@/lib/api/types';
import { categoryOf } from '@/lib/trains/categories';
import { trainIconId } from '@/lib/trains/trainIcon';
import type { OutlineData } from '../globe/Outlines';

/**
 * GeoJSON for the map overlays, built from the same API data the 3D globe uses.
 * Pure functions so they can be unit tested without WebGL.
 */

/** Indian Railways names junctions "… Jn" / "… Junction"; the dataset keeps that suffix. */
export function isJunctionName(name: string): boolean {
  return /\b(JN|JCT|JUNCTION)\.?$/i.test(name.trim());
}

export interface StationProps {
  code: string;
  name: string;
  /** Scheduled services through the station, from the timetable dataset. */
  traffic: number;
  junction: boolean;
}

export function stationsGeoJSON(network: RadarNetwork): FeatureCollection<Point, StationProps> {
  return {
    type: 'FeatureCollection',
    features: network.stations.map(([code, name, lat, lng], i) => ({
      type: 'Feature',
      id: i,
      geometry: { type: 'Point', coordinates: [lng, lat] },
      properties: { code, name, traffic: network.station_traffic[i] ?? 0, junction: isJunctionName(name) },
    })),
  };
}

/** Consecutive timetable points (2016 dataset). Straight lines, not track geometry. */
export function connectionsGeoJSON(network: RadarNetwork): FeatureCollection<LineString, { services: number }> {
  const features: Feature<LineString, { services: number }>[] = [];
  for (const [a, b, services] of network.edges) {
    const sa = network.stations[a];
    const sb = network.stations[b];
    if (!sa || !sb) continue;
    features.push({
      type: 'Feature',
      geometry: { type: 'LineString', coordinates: [[sa[3], sa[2]], [sb[3], sb[2]]] },
      properties: { services },
    });
  }
  return { type: 'FeatureCollection', features };
}

export function outlineGeoJSON(outline: OutlineData): Feature<MultiLineString> {
  const coordinates = outline.rings.map((ring) => {
    const line: [number, number][] = [];
    for (let i = 0; i + 1 < ring.length; i += 2) line.push([ring[i], ring[i + 1]]);
    return line;
  });
  return { type: 'Feature', geometry: { type: 'MultiLineString', coordinates }, properties: {} };
}

export function routeGeoJSON(stops: TrainStop[]): {
  line: Feature<LineString>;
  halts: FeatureCollection<Point, { code: string; name: string }>;
} {
  const mapped = stops.filter((s) => s.station?.latitude != null && s.station?.longitude != null);
  return {
    line: {
      type: 'Feature',
      geometry: { type: 'LineString', coordinates: mapped.map((s) => [s.station!.longitude!, s.station!.latitude!]) },
      properties: {},
    },
    halts: {
      type: 'FeatureCollection',
      features: mapped
        .filter((s) => s.is_halt)
        .map((s) => ({
          type: 'Feature',
          geometry: { type: 'Point', coordinates: [s.station!.longitude!, s.station!.latitude!] },
          properties: { code: s.station!.code, name: s.station!.name },
        })),
    },
  };
}

export interface TrainProps {
  number: string;
  name: string;
  category: TrainCategory;
  location_type: RadarTrain['location_type'];
  is_demo: boolean;
  selected: boolean;
  /** Sprite id (category × position type × state), generated on demand by the map. */
  icon: string;
  /** Draw order: more reliable positions on top. */
  rank: number;
}

const LOCATION_RANK: Record<RadarTrain['location_type'], number> = { reported: 3, estimated: 2, scheduled: 1, unknown: 0 };

function trainFeature(t: RadarTrain, selected: boolean): Feature<Point, TrainProps> {
  const category = categoryOf(t);
  return {
    type: 'Feature',
    geometry: { type: 'Point', coordinates: [t.longitude, t.latitude] },
    properties: {
      number: t.train_number,
      name: t.name,
      category,
      location_type: t.location_type,
      is_demo: t.is_demo,
      selected,
      icon: trainIconId(category, t.location_type, selected),
      rank: LOCATION_RANK[t.location_type] ?? 0,
    },
  };
}

/**
 * Train markers split in two: everything else goes to the clustered source; the selected train
 * gets its own unclustered source so it stays visible above clusters and other layers.
 */
export function trainsGeoJSON(
  trains: RadarTrain[],
  selected: string | null,
): { others: FeatureCollection<Point, TrainProps>; selected: FeatureCollection<Point, TrainProps> } {
  const others: Feature<Point, TrainProps>[] = [];
  const picked: Feature<Point, TrainProps>[] = [];
  for (const t of trains) {
    if (t.train_number === selected) picked.push(trainFeature(t, true));
    else others.push(trainFeature(t, false));
  }
  return { others: { type: 'FeatureCollection', features: others }, selected: { type: 'FeatureCollection', features: picked.slice(0, 1) } };
}

/** Trains cluster up to this zoom; from the next level every train has its own marker. */
export const CLUSTER_MAX_ZOOM = 5;

/** Icon scale per zoom level as [zoom, scale] pairs (the sprite is 36 px at scale 1). */
export const TRAIN_ICON_STOPS = [3, 0.6, 6, 0.8, 9, 0.95, 12, 1.1] as const;

/** Zoom-interpolated icon size multiplied by `k` (zoom may only feed a top-level interpolate, so `k` goes into each stop). */
export function trainIconSize(k: number): ExpressionSpecification {
  const stops: number[] = [];
  for (let i = 0; i < TRAIN_ICON_STOPS.length; i += 2) stops.push(TRAIN_ICON_STOPS[i], +(TRAIN_ICON_STOPS[i + 1] * k).toFixed(3));
  return ['interpolate', ['linear'], ['zoom'], ...stops] as ExpressionSpecification;
}

/** Bounds [[west, south], [east, north]] of a set of [lng, lat] points, or null when empty. */
export function boundsOf(coordinates: [number, number][]): [[number, number], [number, number]] | null {
  if (coordinates.length === 0) return null;
  let [w, s, e, n] = [Infinity, Infinity, -Infinity, -Infinity];
  for (const [lng, lat] of coordinates) {
    w = Math.min(w, lng);
    e = Math.max(e, lng);
    s = Math.min(s, lat);
    n = Math.max(n, lat);
  }
  return [
    [w, s],
    [e, n],
  ];
}
