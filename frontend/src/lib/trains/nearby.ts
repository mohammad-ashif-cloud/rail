import type { LocationType, NearbyTrain } from '@/lib/api/types';

export type RelativeFilter = 'all' | 'ahead' | 'behind' | 'opposite';
export type SourceFilter = 'all' | 'reported' | 'estimated' | 'scheduled';

export interface NearbyGroups {
  ahead: NearbyTrain[];
  behind: NearbyTrain[];
  opposite: NearbyTrain[];
  unknown: NearbyTrain[];
}

/** Groups for the list; "level" (same station/spot) is shown with the trains ahead. Order from the API is kept. */
export function groupNearby(trains: NearbyTrain[]): NearbyGroups {
  const g: NearbyGroups = { ahead: [], behind: [], opposite: [], unknown: [] };
  for (const t of trains) {
    if (t.relative_position === 'ahead' || t.relative_position === 'level') g.ahead.push(t);
    else if (t.relative_position === 'behind') g.behind.push(t);
    else if (t.relative_position === 'opposite') g.opposite.push(t);
    else g.unknown.push(t);
  }
  // Approaching trains first in the opposite group.
  g.opposite.sort((a, b) => Number(b.approaching === true) - Number(a.approaching === true));
  return g;
}

export function filterNearby(trains: NearbyTrain[], relative: RelativeFilter, source: SourceFilter): NearbyTrain[] {
  return trains.filter((t) => {
    if (relative !== 'all') {
      const r = t.relative_position === 'level' ? 'ahead' : t.relative_position;
      if (r !== relative) return false;
    }
    if (source !== 'all' && t.position?.source !== source) return false;
    return true;
  });
}

export function relativeLabel(t: NearbyTrain): string {
  switch (t.relative_position) {
    case 'ahead':
      return 'Ahead';
    case 'behind':
      return 'Behind';
    case 'level':
      return 'Alongside';
    case 'opposite':
      return t.approaching === true ? 'Opposite direction · approaching' : t.approaching === false ? 'Opposite direction · already passed' : 'Opposite direction';
    default:
      return t.direction === 'opposite' ? 'Opposite direction · position unavailable' : 'Position unavailable';
  }
}

export function positionText(t: NearbyTrain): string {
  const p = t.position;
  if (!p) return t.unknown_reason === 'no_position' ? 'No current position' : 'Position unavailable';
  const last = p.last_station?.name ?? p.last_station?.code;
  const next = p.next_station?.name ?? p.next_station?.code;
  if (p.at_station && last) return `At ${last}`;
  if (last && next) return `Between ${last} and ${next}`;
  if (last) return `Last at ${last}`;
  return 'Position known';
}

/** Distance along the route, only when both positions come from the provider (the API enforces this). */
export function distanceText(t: NearbyTrain): string | null {
  if (t.distance_from_selected_km === null) return null;
  const km = Math.round(t.distance_from_selected_km);
  const where = t.relative_position === 'behind' ? 'behind' : t.relative_position === 'opposite' ? (t.approaching ? 'away, approaching' : 'away') : 'ahead';
  return `About ${km} km ${where} along the route`;
}

export const UNKNOWN_REASONS: Record<NonNullable<NearbyTrain['unknown_reason']>, string> = {
  no_position: 'No provider observation and not under way per its timetable right now.',
  off_shared_route: 'Its current position is not on the section it shares with this train.',
  selected_position_unknown: "This train's own position is unknown, so it cannot be placed relative to it.",
};

/** Marker style by position source: provider positions solid, timetable projections hollow and subdued. */
export function markerStyle(source: LocationType | undefined, isDemo = false): 'solid' | 'hollow' {
  return !isDemo && (source === 'reported' || source === 'estimated') ? 'solid' : 'hollow';
}
