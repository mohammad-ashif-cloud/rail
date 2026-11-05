import type { Feature, FeatureCollection, LineString, Point } from 'geojson';
import type { LiveStatus, NearbyTrain } from '@/lib/api/types';
import { markerStyle } from '@/lib/trains/nearby';
import { NEARBY_COLORS, nearbyIconId, type NearbyRelative } from './nearbyIcons';
import type { DisplayState, TimelineRow } from '@/lib/journey/timeline';
import { boundsOf } from '@/components/radar/map/overlays';

/**
 * GeoJSON for the train route map. The line joins the stations' coordinates in route order: it is
 * an approximation, not surveyed track (the OpenStreetMap track itself is drawn by the basemap).
 */

export type StopRole = 'origin' | 'destination' | 'halt' | 'pass';

export interface StopProps {
  sequence: number;
  code: string;
  name: string;
  role: StopRole;
  display: DisplayState;
  /** Draw order: origin/destination and the current stop on top. */
  rank: number;
}

export interface LineProps {
  /** done = up to the current stop; the rest is still ahead (or no progress is known). */
  part: 'done' | 'todo';
  confirmed: boolean;
  /** track = railway track geometry from the provider; approx = straight lines between stations. */
  kind?: 'track' | 'approx';
}

/** Index of the track point nearest to [lng, lat] (planar distance with a latitude correction; fine at route scale). */
export function nearestIndex(track: [number, number][], [lng, lat]: [number, number]): number {
  const k = Math.cos((lat * Math.PI) / 180);
  let best = 0;
  let bestD = Infinity;
  for (let i = 0; i < track.length; i++) {
    const dx = (track[i][0] - lng) * k;
    const dy = track[i][1] - lat;
    const d = dx * dx + dy * dy;
    if (d < bestD) {
      bestD = d;
      best = i;
    }
  }
  return best;
}

/**
 * The provider's track geometry, split at the point nearest the current stop (or wholly travelled when
 * every stop is passed). Without a current stop the whole line is "ahead".
 */
export function trackGeoJSON(track: [number, number][], rows: TimelineRow[]): FeatureCollection<LineString, LineProps> {
  const points = mapped(rows);
  const current = points.find((r) => r.display === 'current' || r.display === 'due-current');
  const allPassed = points.length > 0 && points.every((r) => r.display === 'passed' || r.display === 'due-passed');
  const confirmed = points.some((r) => r.display === 'passed' || r.display === 'current');
  const split = allPassed ? track.length - 1 : current ? nearestIndex(track, coords(current)) : 0;

  const features: Feature<LineString, LineProps>[] = [];
  if (split > 0) {
    features.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: track.slice(0, split + 1) }, properties: { part: 'done', confirmed, kind: 'track' } });
  }
  if (split < track.length - 1) {
    features.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: track.slice(split) }, properties: { part: 'todo', confirmed, kind: 'track' } });
  }
  return { type: 'FeatureCollection', features };
}

function mapped(rows: TimelineRow[]) {
  return rows.filter((r) => r.stop.station?.latitude != null && r.stop.station?.longitude != null);
}

function coords(r: TimelineRow): [number, number] {
  return [r.stop.station!.longitude!, r.stop.station!.latitude!];
}

export function stopsGeoJSON(rows: TimelineRow[]): FeatureCollection<Point, StopProps> {
  const last = rows.length - 1;
  return {
    type: 'FeatureCollection',
    features: mapped(rows).map((r) => {
      const role: StopRole = r.index === 0 ? 'origin' : r.index === last ? 'destination' : r.stop.is_halt ? 'halt' : 'pass';
      const current = r.display === 'current' || r.display === 'due-current';
      return {
        type: 'Feature',
        id: r.stop.sequence,
        geometry: { type: 'Point', coordinates: coords(r) },
        properties: {
          sequence: r.stop.sequence,
          code: r.stop.station!.code,
          name: r.stop.station!.name,
          role,
          display: r.display,
          rank: (role === 'origin' || role === 'destination' ? 2 : role === 'halt' ? 1 : 0) + (current ? 3 : 0),
        },
      };
    }),
  };
}

/** The route split at the current stop: the travelled part and the part ahead. */
export function routeGeoJSON(rows: TimelineRow[]): FeatureCollection<LineString, LineProps> {
  const points = mapped(rows);
  const current = points.findIndex((r) => r.display === 'current' || r.display === 'due-current');
  const allPassed = points.length > 0 && points.every((r) => r.display === 'passed' || r.display === 'due-passed');
  const split = allPassed ? points.length - 1 : current;
  const confirmed = points.some((r) => r.display === 'passed' || r.display === 'current');

  const features: Feature<LineString, LineProps>[] = [];
  const line = (from: number, to: number, part: LineProps['part']) => {
    const c = points.slice(from, to + 1).map(coords);
    if (c.length >= 2) features.push({ type: 'Feature', geometry: { type: 'LineString', coordinates: c }, properties: { part, confirmed, kind: 'approx' } });
  };
  if (split > 0) line(0, split, 'done');
  line(Math.max(0, split), points.length - 1, 'todo');
  return { type: 'FeatureCollection', features };
}

/**
 * The train marker: only for a position belonging to the selected journey date, never for a future
 * journey, and never for an unknown position.
 */
export function trainGeoJSON(live: LiveStatus | null): FeatureCollection<Point, { type: string; label: string; number: string }> {
  const loc = live?.location;
  const valid =
    live && live.phase !== 'future' && loc && loc.type !== 'unknown' && loc.latitude !== null && loc.longitude !== null;
  return {
    type: 'FeatureCollection',
    features: valid
      ? [
          {
            type: 'Feature',
            geometry: { type: 'Point', coordinates: [loc.longitude!, loc.latitude!] },
            properties: { type: loc.type, label: loc.label, number: live.train_number },
          },
        ]
      : [],
  };
}

export interface NearbyProps {
  number: string;
  relative: NearbyRelative;
  style: 'solid' | 'hollow';
  icon: string;
  color: string;
}

/**
 * Other trains with a position that could be placed relative to the selected train. Positions come from
 * the API as returned (never moved or snapped); trains that cannot be placed are listed, not drawn.
 */
export function nearbyGeoJSON(trains: NearbyTrain[]): FeatureCollection<Point, NearbyProps> {
  const features: Feature<Point, NearbyProps>[] = [];
  for (const t of trains) {
    const p = t.position;
    if (!p || t.relative_position === 'unknown') continue;
    const relative = t.relative_position as NearbyRelative;
    const style = markerStyle(p.source, p.is_demo);
    features.push({
      type: 'Feature',
      geometry: { type: 'Point', coordinates: [p.longitude, p.latitude] },
      properties: { number: t.number, relative, style, icon: nearbyIconId(relative, style), color: NEARBY_COLORS[relative] },
    });
  }
  return { type: 'FeatureCollection', features };
}

export function routeBounds(rows: TimelineRow[]) {
  return boundsOf(mapped(rows).map(coords));
}

/** Padding around the fitted route: tighter on phones so the route is not shrunk too far. */
export function fitPadding(width: number) {
  const p = width < 576 ? 28 : 48;
  return { top: p + 8, bottom: p, left: p, right: p };
}

/** Never zoom in further than this when fitting (a short route would otherwise fill the map with one town). */
export const FIT_MAX_ZOOM = 10;
