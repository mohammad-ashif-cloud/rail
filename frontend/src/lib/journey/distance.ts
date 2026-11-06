import type { LiveStatus, LocationType, TrainStop } from '@/lib/api/types';
import { buildLine, placeStops, project, segmentAt, type LngLat } from '@/lib/onboard/route';

/**
 * Distance travelled and still to go, on the route's official km markers (`distance_km`), for the position in the
 * journey status. The position keeps its kind: an estimated or timetable position gives estimated distances, and the
 * page says so. No position, no distances.
 */
export interface RouteDistance {
  coveredKm: number;
  totalKm: number;
  leftKm: number;
  /** The next halt ahead of the position, with the km to it. */
  next: { code: string; name: string; km: number } | null;
  basis: Exclude<LocationType, 'unknown'>;
}

/** Halts ahead closer than this count as reached (the position is at the platform). */
const AT_STATION_KM = 0.3;

export function routeDistance(stops: TrainStop[], live: LiveStatus | null, track: LngLat[] | null): RouteDistance | null {
  if (!live || live.phase !== 'current' || live.location.type === 'unknown') return null;
  const measured = stops.filter((s) => s.station && s.distance_km !== null);
  const last = measured[measured.length - 1];
  if (!last || measured.length < 2) return null;
  const totalKm = last.distance_km!;
  const covered = coveredKm(measured, live, track);
  if (covered === null) return null;
  const coveredClamped = Math.min(totalKm, Math.max(0, covered));
  const next = measured.find((s) => s.is_halt && s.distance_km! - coveredClamped > AT_STATION_KM) ?? null;
  return {
    coveredKm: coveredClamped,
    totalKm,
    leftKm: totalKm - coveredClamped,
    next: next ? { code: next.station!.code, name: next.station!.name, km: next.distance_km! - coveredClamped } : null,
    basis: live.location.type,
  };
}

function coveredKm(measured: TrainStop[], live: LiveStatus, track: LngLat[] | null): number | null {
  const { latitude, longitude } = live.location;
  const kmOf = (code: string | null | undefined) => measured.find((s) => s.station!.code === code)?.distance_km ?? null;
  if (latitude === null || longitude === null) {
    // Without coordinates only a reported stop at a station places the train.
    return live.running_status === 'at_station' ? kmOf(live.last_station?.code) : null;
  }

  const stationPoints = measured.filter((s) => s.station!.latitude !== null && s.station!.longitude !== null).map((s) => [s.station!.longitude!, s.station!.latitude!] as LngLat);
  const line = buildLine(track && track.length >= 2 ? track : stationPoints);
  if (line.points.length < 2) return null;
  const placed = placeStops(line, measured, live.journey_date).filter((p) => p.alongKm !== null);
  const distanceBySequence = new Map(measured.map((s) => [s.sequence, s.distance_km!]));

  // The status names the stretch the train is on: search only there, so a route passing the same place twice is not confused.
  const from = placed.find((p) => p.code === live.segment?.from);
  const to = placed.find((p) => p.code === live.segment?.to && (!from || p.sequence > from.sequence));
  const p =
    from && to && to.alongKm! > from.alongKm!
      ? project(line, latitude, longitude, segmentAt(line, from.alongKm!), segmentAt(line, to.alongKm!))
      : project(line, latitude, longitude);
  if (!p) return null;

  // Line km -> official km, linearly between the placed stops around the position.
  let before = placed[0];
  let after = placed[placed.length - 1];
  for (const s of placed) {
    if (s.alongKm! <= p.alongKm) before = s;
    else {
      after = s;
      break;
    }
  }
  const b = distanceBySequence.get(before.sequence)!;
  const a = distanceBySequence.get(after.sequence)!;
  const span = after.alongKm! - before.alongKm!;
  if (span <= 0) return b;
  return b + ((p.alongKm - before.alongKm!) / span) * (a - b);
}

/** "12 km" / "0.4 km" / "0 km": whole km from 10 km up. */
export function formatKm(km: number): string {
  if (km === 0) return '0 km';
  return km >= 10 ? `${Math.round(km)} km` : `${(Math.round(km * 10) / 10).toFixed(1)} km`;
}
