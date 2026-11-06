import type { TrainStop } from '@/lib/api/types';
import { distanceKm } from '@/lib/geo';

/**
 * On-device journey maths for on-board tracking: everything here runs offline on the saved journey pack.
 * Positions come from the passenger's own phone GPS; nothing here ever describes the train's official status.
 */

/** [lng, lat] like GeoJSON. */
export type LngLat = [number, number];

export interface RouteLine {
  points: LngLat[];
  /** Cumulative km from the first point, one per point. */
  cumKm: number[];
  totalKm: number;
}

export interface PlacedStop {
  sequence: number;
  code: string;
  name: string;
  isHalt: boolean;
  /** Distance along the route line; null when the stop has no coordinates. */
  alongKm: number | null;
  /** Scheduled instants (epoch ms) from the timetable, null when the time is missing. */
  arrival: number | null;
  departure: number | null;
}

export interface Projection {
  alongKm: number;
  offKm: number;
  segment: number;
}

export interface Fix {
  lat: number;
  lng: number;
  /** Metres (68 % confidence radius from the Geolocation API). */
  accuracy: number;
  /** m/s from the device, null when it did not report one. */
  speed: number | null;
  timestamp: number;
  /** Android reports locations from mock-location apps; those are never shared. */
  simulated?: boolean;
}

export interface Located {
  alongKm: number;
  offRouteKm: number;
  onRoute: boolean;
  /** Last passenger halt behind the position (pass-through timing points are skipped). */
  previousHalt: PlacedStop | null;
  nextHalt: PlacedStop | null;
  /** The halt the position is at (within AT_HALT_KM), if any. */
  atHalt: PlacedStop | null;
  kmToNext: number | null;
}

const KM_PER_DEG_LAT = 110.574;
const KM_PER_DEG_LNG_EQUATOR = 111.32;
const AT_HALT_KM = 0.4;
/** Fastest plausible Indian train plus GPS noise, used to keep each fix near the previous one on looping routes. */
const MAX_SPEED_KMH = 180;

export function buildLine(points: LngLat[]): RouteLine {
  const cumKm = [0];
  for (let i = 1; i < points.length; i++) {
    const [lng1, lat1] = points[i - 1];
    const [lng2, lat2] = points[i];
    cumKm.push(cumKm[i - 1] + distanceKm(lat1, lng1, lat2, lng2));
  }
  return { points, cumKm, totalKm: cumKm[cumKm.length - 1] ?? 0 };
}

/** Closest point on the line to (lat, lng), searching segments first..last (inclusive). */
export function project(line: RouteLine, lat: number, lng: number, first = 0, last = line.points.length - 2): Projection | null {
  let best: Projection | null = null;
  const kx = KM_PER_DEG_LNG_EQUATOR * Math.cos((lat * Math.PI) / 180);
  for (let i = Math.max(0, first); i <= Math.min(last, line.points.length - 2); i++) {
    // Local flat projection around the fix: accurate to metres over one segment.
    const [aLng, aLat] = line.points[i];
    const [bLng, bLat] = line.points[i + 1];
    const ax = (aLng - lng) * kx;
    const ay = (aLat - lat) * KM_PER_DEG_LAT;
    const bx = (bLng - lng) * kx;
    const by = (bLat - lat) * KM_PER_DEG_LAT;
    const dx = bx - ax;
    const dy = by - ay;
    const len2 = dx * dx + dy * dy;
    const t = len2 === 0 ? 0 : Math.min(1, Math.max(0, -(ax * dx + ay * dy) / len2));
    const offKm = Math.hypot(ax + t * dx, ay + t * dy);
    if (!best || offKm < best.offKm) {
      best = { alongKm: line.cumKm[i] + t * (line.cumKm[i + 1] - line.cumKm[i]), offKm, segment: i };
    }
  }
  return best;
}

/** Epoch ms of a timetable clock time ("HH:MM", IST) on day `day` of the journey starting `journeyDate`. */
export function scheduledInstant(journeyDate: string, day: number, time: string | null): number | null {
  if (!time || !/^\d{2}:\d{2}/.test(time)) return null;
  const [y, m, d] = journeyDate.split('-').map(Number);
  const utc = Date.UTC(y, m - 1, d + Math.max(0, day - 1), Number(time.slice(0, 2)), Number(time.slice(3, 5)));
  return utc - 330 * 60_000;
}

/**
 * Places each stop on the line, in route order: a stop is only searched for at or after the previous stop's segment,
 * so a route that passes near the same place twice keeps its order.
 */
export function placeStops(line: RouteLine, stops: TrainStop[], journeyDate: string): PlacedStop[] {
  let fromSegment = 0;
  let minAlong = 0;
  return stops
    .filter((s) => s.station)
    .map((s) => {
      const station = s.station!;
      let alongKm: number | null = null;
      if (station.latitude !== null && station.longitude !== null && line.points.length >= 2) {
        const p = project(line, station.latitude, station.longitude, fromSegment);
        if (p) {
          fromSegment = p.segment;
          alongKm = Math.max(minAlong, p.alongKm);
          minAlong = alongKm;
        }
      }
      return {
        sequence: s.sequence,
        code: station.code,
        name: station.name,
        isHalt: s.is_halt,
        alongKm,
        arrival: scheduledInstant(journeyDate, s.day, s.arrival_time),
        departure: scheduledInstant(journeyDate, s.day, s.departure_time),
      };
    });
}

/**
 * Where a GPS fix sits on the route. With a previous position, only the part of the line reachable since then is
 * searched first (keeps the position from jumping on routes that loop back); the whole line is the fallback.
 */
export function locate(
  line: RouteLine,
  stops: PlacedStop[],
  fix: Fix,
  offRouteThresholdKm: number,
  previous?: { alongKm: number; timestamp: number } | null,
): Located | null {
  if (line.points.length < 2) return null;
  let p: Projection | null = null;
  if (previous) {
    const hours = Math.max(0, fix.timestamp - previous.timestamp) / 3_600_000;
    const reach = 5 + MAX_SPEED_KMH * hours;
    const first = segmentAt(line, previous.alongKm - reach);
    const last = segmentAt(line, previous.alongKm + reach);
    p = project(line, fix.lat, fix.lng, first, last);
    if (p && p.offKm > offRouteThresholdKm) p = null;
  }
  p ??= project(line, fix.lat, fix.lng);
  if (!p) return null;

  // GPS accuracy widens the tolerance: a 2 km fix can't be called off-route at 1.5 km.
  const onRoute = p.offKm <= offRouteThresholdKm + fix.accuracy / 1000;
  const halts = stops.filter((s) => s.isHalt && s.alongKm !== null);
  const atHalt = halts.find((s) => Math.abs(s.alongKm! - p.alongKm) <= AT_HALT_KM) ?? null;
  let previousHalt: PlacedStop | null = null;
  let nextHalt: PlacedStop | null = null;
  for (const s of halts) {
    if (s === atHalt) continue;
    if (s.alongKm! < p.alongKm) previousHalt = s;
    else if (!nextHalt) nextHalt = s;
  }
  if (atHalt) previousHalt = atHalt;
  return {
    alongKm: p.alongKm,
    offRouteKm: p.offKm,
    onRoute,
    previousHalt,
    nextHalt,
    atHalt,
    kmToNext: nextHalt ? Math.max(0, nextHalt.alongKm! - p.alongKm) : null,
  };
}

/**
 * A station the train passes without stopping, within `withinKm` of the position (for "Passing X" on board).
 * Pass-through points are only shown as orientation, never as stops.
 */
export function passingPoint(stops: PlacedStop[], alongKm: number, withinKm = 1): PlacedStop | null {
  let best: PlacedStop | null = null;
  for (const s of stops) {
    if (s.isHalt || s.alongKm === null) continue;
    const d = Math.abs(s.alongKm - alongKm);
    if (d <= withinKm && (!best || d < Math.abs(best.alongKm! - alongKm))) best = s;
  }
  return best;
}

/** Index of the line segment containing `km` along the line (clamped to the ends). */
export function segmentAt(line: RouteLine, km: number): number {
  const n = line.points.length - 1;
  for (let i = 0; i < n; i++) if (line.cumKm[i + 1] >= km) return i;
  return Math.max(0, n - 1);
}

/**
 * Ground speed in km/h measured by the phone: the device's own speed when it reports one, otherwise distance along
 * the route over the last minute of fixes (needs at least 15 s of history). Null when there is not enough data.
 */
export function measuredSpeedKmh(history: { alongKm: number; timestamp: number; speed: number | null }[]): number | null {
  const last = history[history.length - 1];
  if (!last) return null;
  if (last.speed !== null && last.speed >= 0) return last.speed * 3.6;
  const window = history.filter((h) => last.timestamp - h.timestamp <= 60_000);
  const first = window[0];
  const seconds = (last.timestamp - first.timestamp) / 1000;
  if (seconds < 15) return null;
  return (Math.abs(last.alongKm - first.alongKm) / seconds) * 3600;
}

/** Minutes to cover `km` at `speedKmh`, only when actually moving (≥ 10 km/h). */
export function minutesAtSpeed(km: number | null, speedKmh: number | null): number | null {
  if (km === null || speedKmh === null || speedKmh < 10) return null;
  return Math.round((km / speedKmh) * 60);
}

export type TimetablePosition =
  | { state: 'not_started'; next: PlacedStop | null }
  | { state: 'at'; stop: PlacedStop; next: PlacedStop | null }
  | { state: 'between'; previous: PlacedStop; next: PlacedStop }
  | { state: 'finished'; last: PlacedStop | null };

/** Where the timetable says the train should be at `now`, assuming on-time running (halts only). */
export function timetablePosition(stops: PlacedStop[], now: number): TimetablePosition {
  const halts = stops.filter((s) => s.isHalt);
  const first = halts[0];
  const last = halts[halts.length - 1];
  if (!first) return { state: 'finished', last: null };
  if (first.departure !== null && now < first.departure) return { state: 'not_started', next: first };
  for (let i = 0; i < halts.length; i++) {
    const s = halts[i];
    const arrive = s.arrival ?? s.departure;
    const depart = s.departure ?? s.arrival;
    if (arrive !== null && depart !== null && now >= arrive && now < depart) return { state: 'at', stop: s, next: halts[i + 1] ?? null };
    const next = halts[i + 1];
    const nextArrive = next ? (next.arrival ?? next.departure) : null;
    if (next && depart !== null && nextArrive !== null && now >= depart && now < nextArrive) return { state: 'between', previous: s, next };
  }
  return { state: 'finished', last: last ?? null };
}

/**
 * How late the train is by the passenger's own GPS: the fix time against the time the timetable has the train at the
 * same point of the route (interpolated between timed stops; the halt window while at a stop). Minutes, positive = late.
 * Null before the first or after the last timed stop. An estimate: an outdated timetable makes it wrong.
 */
export function gpsDelayMinutes(stops: PlacedStop[], alongKm: number, timestamp: number): number | null {
  const timed = stops.filter((s) => s.alongKm !== null && (s.arrival !== null || s.departure !== null));
  const at = timed.find((s) => Math.abs(s.alongKm! - alongKm) <= AT_HALT_KM);
  if (at) {
    // Waiting at a stop before its departure time is not early running.
    const leaves = (at.departure ?? at.arrival)!;
    return Math.max(0, Math.round((timestamp - leaves) / 60_000));
  }
  let before: PlacedStop | null = null;
  let after: PlacedStop | null = null;
  for (const s of timed) {
    if (s.alongKm! < alongKm) before = s;
    else if (!after) after = s;
  }
  if (!before || !after) return null;
  const from = (before.departure ?? before.arrival)!;
  const to = (after.arrival ?? after.departure)!;
  const span = after.alongKm! - before.alongKm!;
  const due = span > 0 ? from + ((alongKm - before.alongKm!) / span) * (to - from) : from;
  return Math.round((timestamp - due) / 60_000);
}
